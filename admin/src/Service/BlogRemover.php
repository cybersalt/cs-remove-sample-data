<?php
/**
 * @package    Cybersalt.Component.Removesampledata
 * @copyright  Copyright (C) 2026 Cybersalt. All rights reserved.
 * @license    GNU General Public License version 2 or later
 */

namespace Cybersalt\Component\Removesampledata\Administrator\Service;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

class BlogRemover
{
    private DatabaseInterface $db;
    private ActionLogger $logger;

    public function __construct(DatabaseInterface $db, ActionLogger $logger)
    {
        $this->db     = $db;
        $this->logger = $logger;
    }

    /**
     * Remove the items the caller selected (filtered version of the detection result).
     * Order respects FK dependencies: modules -> menu items -> menu types ->
     * field values -> articles -> categories -> workflows (stages/transitions first) ->
     * tags -> fields -> field groups.
     */
    public function remove(array $selected): array
    {
        $counts = ['removed' => 0, 'failed' => 0, 'skipped' => 0];

        $this->logger->info('start', 'blog', '', 'Blog sample data removal started');
        $cleaner = new RelatedRowsCleaner($this->db, $this->logger);
        $ids     = fn (string $group) => array_map(fn ($i) => (int) $i['id'], $selected[$group] ?? []);

        // 1. Menu items — never the site's home page, never a parent of an
        //    item the user is keeping.
        $keepItems = $cleaner->menuItemsToKeep($ids('menu_items'), true);
        $menuItems = [];
        foreach ($selected['menu_items'] ?? [] as $item) {
            if (isset($keepItems[(int) $item['id']])) {
                $this->logger->warning('skip', 'menu_item', (string) $item['id'], $item['title'], $keepItems[(int) $item['id']]);
                $counts['skipped']++;
                continue;
            }
            $menuItems[] = $item;
        }
        $cleaner->beforeMenuItems(array_column($menuItems, 'id'));
        foreach ($menuItems as $item) {
            $this->deleteRow('#__menu', 'id', (int) $item['id'], $item['title'], 'menu_item', $counts);
        }

        // 2. Menu types — only once they are empty, so items the user kept
        //    never end up in a menu that no longer exists.
        foreach ($selected['menu_types'] ?? [] as $item) {
            if (!empty($item['menutype']) && $cleaner->menuTypeStillInUse((string) $item['menutype'])) {
                $this->logger->warning('skip', 'menu_type', (string) $item['id'], $item['title'], 'Menu still has items you chose to keep');
                $counts['skipped']++;
                continue;
            }
            if (!empty($item['menutype']) && $cleaner->menuTypeShownByKeptModule((string) $item['menutype'], $ids('modules'))) {
                $this->logger->warning('skip', 'menu_type', (string) $item['id'], $item['title'], 'A menu module you chose to keep shows it');
                $counts['skipped']++;
                continue;
            }
            $this->deleteRow('#__menu_types', 'id', (int) $item['id'], $item['title'], 'menu_type', $counts);
        }

        // 3. Modules (with their page assignments and ACL assets). A menu
        //    module stays while the menu it shows is still there.
        $modules = [];
        foreach ($selected['modules'] ?? [] as $item) {
            if ($cleaner->menuModuleShowsKeptMenu((int) $item['id'])) {
                $this->logger->warning('skip', 'module', (string) $item['id'], $item['title'], 'It shows a menu you chose to keep');
                $counts['skipped']++;
                continue;
            }
            $modules[] = $item;
        }
        $cleaner->beforeModules(array_column($modules, 'id'));
        foreach ($modules as $item) {
            $this->deleteRow('#__modules', 'id', (int) $item['id'], $item['title'], 'module', $counts);
        }

        // 4. Articles, after their field values, featured rows, workflow
        //    associations, tag maps and assets. An article or category that
        //    a remaining menu item links to stays, so that page (perhaps the
        //    home page) does not turn into "not found".
        $linked   = RelatedRowsCleaner::linkedContentIds($this->db);
        $articles = [];
        foreach ($selected['articles'] ?? [] as $item) {
            if (isset($linked['article'][(int) $item['id']])) {
                $this->logger->warning('skip', 'article', (string) $item['id'], $item['title'], 'A menu item you chose to keep links to it');
                $counts['skipped']++;
                continue;
            }
            $articles[] = $item;
        }
        $cleaner->beforeArticles(array_column($articles, 'id'));
        foreach ($articles as $item) {
            $this->deleteRow('#__content', 'id', (int) $item['id'], $item['title'], 'article', $counts);
        }

        // 5. Content categories — skipped if they still hold articles or
        //    sub-categories the user is keeping, or a menu item links to them.
        foreach ($cleaner->deepestFirst($selected['categories'] ?? []) as $item) {
            if (isset($linked['category'][(int) $item['id']])) {
                $this->logger->warning('skip', 'category', (string) $item['id'], $item['title'], 'A menu item you chose to keep links to it');
                $counts['skipped']++;
                continue;
            }
            if ($cleaner->categoryStillInUse((int) $item['id'])) {
                $this->logger->warning('skip', 'category', (string) $item['id'], $item['title'], 'Category still holds content you chose to keep');
                $counts['skipped']++;
                continue;
            }
            $cleaner->beforeCategories([(int) $item['id']]);
            $this->deleteRow('#__categories', 'id', (int) $item['id'], $item['title'], 'category', $counts);
        }

        // 6. Workflow transitions -> stages -> workflow. Stages and
        //    transitions follow their workflow's tick, so a workflow is
        //    never left without stages and a stage never without its
        //    workflow. The site's default workflow is never removed.
        $workflows = [];
        foreach ($selected['workflows'] ?? [] as $item) {
            if ($cleaner->workflowIsDefault((int) $item['id'])) {
                $this->logger->warning('skip', 'workflow', (string) $item['id'], $item['title'], 'This is the site\'s default workflow');
                $counts['skipped']++;
                continue;
            }
            $workflows[] = $item;
        }
        $workflowIds = array_map(fn ($i) => (int) $i['id'], $workflows);
        $stages      = $cleaner->workflowChildren('#__workflow_stages', $workflowIds);
        $transitions = $cleaner->workflowChildren('#__workflow_transitions', $workflowIds);
        $cleaner->beforeWorkflows($workflowIds, array_column($stages, 'id'), array_column($transitions, 'id'));
        foreach ($transitions as $item) {
            $this->deleteRow('#__workflow_transitions', 'id', (int) $item['id'], $item['title'], 'workflow_transition', $counts);
        }
        foreach ($stages as $item) {
            $this->deleteRow('#__workflow_stages', 'id', (int) $item['id'], $item['title'], 'workflow_stage', $counts);
        }
        foreach ($workflows as $item) {
            $this->deleteRow('#__workflows', 'id', (int) $item['id'], $item['title'], 'workflow', $counts);
        }

        // 7. Tags — a tag stays while a tag the user is keeping sits below it.
        $keepTags = $cleaner->tagsToKeep($ids('tags'));
        $tags     = [];
        foreach ($selected['tags'] ?? [] as $item) {
            if (isset($keepTags[(int) $item['id']])) {
                $this->logger->warning('skip', 'tag', (string) $item['id'], $item['title'], 'A tag you chose to keep is nested under it');
                $counts['skipped']++;
                continue;
            }
            $tags[] = $item;
        }
        $cleaner->beforeTags(array_column($tags, 'id'));
        foreach ($tags as $item) {
            $this->deleteRow('#__tags', 'id', (int) $item['id'], $item['title'], 'tag', $counts);
        }

        // 8. Fields then field groups. The sample articles' values went with
        //    them in step 4, so a field that still has values is in use on
        //    articles being kept; a group that still has fields is in use.
        foreach ($selected['fields'] ?? [] as $item) {
            if ($cleaner->fieldStillInUse((int) $item['id'])) {
                $this->logger->warning('skip', 'field', (string) $item['id'], $item['title'], 'Field still has values on articles you chose to keep');
                $counts['skipped']++;
                continue;
            }
            $cleaner->beforeFields([(int) $item['id']]);
            $this->deleteRow('#__fields', 'id', (int) $item['id'], $item['title'], 'field', $counts);
        }
        foreach ($selected['field_groups'] ?? [] as $item) {
            if ($cleaner->fieldGroupStillInUse((int) $item['id'])) {
                $this->logger->warning('skip', 'field_group', (string) $item['id'], $item['title'], 'Field group still holds fields you chose to keep');
                $counts['skipped']++;
                continue;
            }
            $cleaner->beforeFieldGroups([(int) $item['id']]);
            $this->deleteRow('#__fields_groups', 'id', (int) $item['id'], $item['title'], 'field_group', $counts);
        }

        // 9. Re-number the nested-set trees rows were taken out of.
        $cleaner->rebuildTrees();

        $this->logger->success('finish', 'blog', '', 'Blog sample data removal complete', $counts);
        return $counts;
    }

    /**
     * A failed delete throws: the caller runs the removal in one database
     * transaction and rolls it all back rather than leave a half-removed set.
     */
    private function deleteRow(string $table, string $idCol, int $id, string $label = '', string $logType = '', ?array &$counts = null, bool $countIt = true): void
    {
        $query = $this->db->createQuery()
            ->delete($this->db->quoteName($table))
            ->where($this->db->quoteName($idCol) . ' = ' . (int) $id);
        $this->db->setQuery($query)->execute();

        if ($countIt && $counts !== null) {
            $counts['removed']++;
        }
        if ($logType !== '') {
            $this->logger->success('delete', $logType, (string) $id, $label);
        }
    }
}
