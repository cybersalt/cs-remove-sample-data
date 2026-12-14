<?php
/**
 * @package    Cybersalt.Component.Removesampledata
 * @copyright  Copyright (C) 2026 Cybersalt Consulting Ltd. All rights reserved.
 * @license    GNU General Public License version 2 or later; see LICENSE
 *
 * Removes the rows that hang off a deleted item in other tables (ACL assets,
 * workflow associations, tag maps, module/menu assignments) and rebuilds the
 * nested-set trees afterwards, so a removal leaves no orphans behind.
 */

namespace Cybersalt\Component\Removesampledata\Administrator\Service;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

class RelatedRowsCleaner
{
    private DatabaseInterface $db;
    private ActionLogger $logger;

    /** @var string[] nested-set tables touched in this run */
    private array $dirtyTrees = [];

    public function __construct(DatabaseInterface $db, ActionLogger $logger)
    {
        $this->db     = $db;
        $this->logger = $logger;
    }

    /** Rows tied to articles that are about to be deleted. */
    public function beforeArticles(array $ids): void
    {
        $ids = $this->ints($ids);
        if (!$ids) {
            return;
        }
        $in = implode(',', $ids);
        // Custom-field values belong to a field with a context. Only touch
        // values of article fields: a user or contact with the same id has
        // its own values in the same table.
        $this->run(
            'DELETE FROM ' . $this->db->quoteName('#__fields_values')
            . ' WHERE ' . $this->db->quoteName('item_id') . ' IN (' . $this->quotedStrings($ids) . ')'
            . ' AND ' . $this->db->quoteName('field_id') . ' IN (SELECT ' . $this->db->quoteName('id') . ' FROM ' . $this->db->quoteName('#__fields')
            . ' WHERE ' . $this->db->quoteName('context') . ' = ' . $this->db->quote('com_content.article') . ')',
            'field_value',
            '#__fields_values'
        );
        $this->deleteWhere('#__content_frontpage', $this->db->quoteName('content_id') . ' IN (' . $in . ')', 'content_frontpage');
        $this->deleteWhere(
            '#__workflow_associations',
            $this->db->quoteName('item_id') . ' IN (' . $in . ') AND ' . $this->db->quoteName('extension') . ' = ' . $this->db->quote('com_content.article'),
            'workflow_association'
        );
        $this->deleteWhere(
            '#__contentitem_tag_map',
            $this->db->quoteName('content_item_id') . ' IN (' . $in . ') AND ' . $this->db->quoteName('type_alias') . ' = ' . $this->db->quote('com_content.article'),
            'tag_map'
        );
        $this->deleteWhere(
            '#__ucm_content',
            $this->db->quoteName('core_content_item_id') . ' IN (' . $in . ') AND ' . $this->db->quoteName('core_type_alias') . ' = ' . $this->db->quote('com_content.article'),
            'ucm_content'
        );
        $this->deleteWhere(
            '#__associations',
            $this->db->quoteName('id') . ' IN (' . $in . ') AND ' . $this->db->quoteName('context') . ' = ' . $this->db->quote('com_content.item'),
            'association'
        );
        $this->deleteWhere(
            '#__history',
            $this->db->quoteName('item_id') . ' IN (' . implode(',', array_map(fn ($id) => $this->db->quote('com_content.article.' . $id), $ids)) . ')',
            'history'
        );
        $this->deleteWhere('#__content_rating', $this->db->quoteName('content_id') . ' IN (' . $in . ')', 'rating');
        $this->removeFromSmartSearch(array_map(fn ($id) => 'index.php?option=com_content&view=article&id=' . $id, $ids));
        $this->deleteAssets(array_map(fn ($id) => 'com_content.article.' . $id, $ids));
    }

    /**
     * Drop removed items from the Smart Search index, so search results do
     * not lead to "not found" pages. Best effort: a stale search entry is
     * not worth rolling back a removal for.
     */
    private function removeFromSmartSearch(array $urls): void
    {
        if (!$urls || !class_exists(\Joomla\Component\Finder\Administrator\Indexer\Indexer::class)) {
            return;
        }
        try {
            $where = [];
            foreach ($urls as $url) {
                $where[] = $this->db->quoteName('url') . ' = ' . $this->db->quote($url);
                $where[] = $this->db->quoteName('url') . ' LIKE ' . $this->db->quote($this->db->escape($url, true) . '&%', false);
            }
            $q = $this->db->createQuery()
                ->select($this->db->quoteName('link_id'))
                ->from($this->db->quoteName('#__finder_links'))
                ->where('(' . implode(' OR ', $where) . ')');
            $linkIds = array_map('intval', $this->db->setQuery($q)->loadColumn() ?: []);
            if (!$linkIds) {
                return;
            }
            $indexer = new \Joomla\Component\Finder\Administrator\Indexer\Indexer($this->db);
            foreach ($linkIds as $linkId) {
                $indexer->remove($linkId, false);
            }
            $this->logger->info('bulk-delete', 'smart_search', '', '#__finder_links rows', ['affected' => count($linkIds)]);
        } catch (\Throwable $e) {
            $this->logger->warning('bulk-delete', 'smart_search', '', 'Smart Search index not updated; run Smart Search > Index to refresh it', $e->getMessage());
        }
    }

    public function beforeCategories(array $ids): void
    {
        $ids = $this->ints($ids);
        if (!$ids) {
            return;
        }
        $in = implode(',', $ids);
        $this->deleteWhere(
            '#__associations',
            $this->db->quoteName('id') . ' IN (' . $in . ') AND ' . $this->db->quoteName('context') . ' = ' . $this->db->quote('com_categories.item'),
            'association'
        );
        $this->deleteWhere(
            '#__contentitem_tag_map',
            $this->db->quoteName('content_item_id') . ' IN (' . $in . ') AND ' . $this->db->quoteName('type_alias') . ' = ' . $this->db->quote('com_content.category'),
            'tag_map'
        );
        // #__fields_categories rows for the category are left alone, as
        // Joomla's own category delete does: a field with no category rows
        // shows on every article, so removing a field's only assignment would
        // spread one of the site's own fields across the whole site.
        $this->removeFromSmartSearch(array_map(fn ($id) => 'index.php?option=com_content&view=category&id=' . $id, $ids));
        $this->deleteAssets(array_map(fn ($id) => 'com_content.category.' . $id, $ids));
        $this->dirtyTrees['#__categories'] = true;
    }

    public function beforeModules(array $ids): void
    {
        $ids = $this->ints($ids);
        if (!$ids) {
            return;
        }
        $this->deleteWhere('#__modules_menu', $this->db->quoteName('moduleid') . ' IN (' . implode(',', $ids) . ')', 'module_assignment');
        $this->deleteAssets(array_map(fn ($id) => 'com_modules.module.' . $id, $ids));
    }

    public function beforeMenuItems(array $ids): void
    {
        $ids = $this->ints($ids);
        if (!$ids) {
            return;
        }
        $in = implode(',', $ids);
        // "Only on these pages" assignments to these pages. The negative
        // "on all pages except" rows stay, as Joomla's own menu-item delete
        // leaves them: a module with no rows left at all is shown nowhere.
        $this->deleteWhere('#__modules_menu', $this->db->quoteName('menuid') . ' IN (' . $in . ')', 'module_assignment');
        $this->deleteWhere(
            '#__associations',
            $this->db->quoteName('id') . ' IN (' . $in . ') AND ' . $this->db->quoteName('context') . ' = ' . $this->db->quote('com_menus.item'),
            'association'
        );
        $this->dirtyTrees['#__menu'] = true;
    }

    public function beforeTags(array $ids): void
    {
        $ids = $this->ints($ids);
        if (!$ids) {
            return;
        }
        $this->deleteWhere('#__contentitem_tag_map', $this->db->quoteName('tag_id') . ' IN (' . implode(',', $ids) . ')', 'tag_map');
        $this->dirtyTrees['#__tags'] = true;
    }

    public function beforeFields(array $ids): void
    {
        $ids = $this->ints($ids);
        if (!$ids) {
            return;
        }
        $this->deleteWhere('#__fields_values', $this->db->quoteName('field_id') . ' IN (' . implode(',', $ids) . ')', 'field_value');
        $this->deleteWhere('#__fields_categories', $this->db->quoteName('field_id') . ' IN (' . implode(',', $ids) . ')', 'field_category');
        $this->deleteAssets(array_map(fn ($id) => 'com_content.field.' . $id, $ids));
    }

    public function beforeFieldGroups(array $ids): void
    {
        $ids = $this->ints($ids);
        if ($ids) {
            $this->deleteAssets(array_map(fn ($id) => 'com_content.fieldgroup.' . $id, $ids));
        }
    }

    public function beforeWorkflows(array $workflowIds, array $stageIds, array $transitionIds): void
    {
        $stageIds    = $this->ints($stageIds);
        $workflowIds = $this->ints($workflowIds);

        // Articles that stay on the site but sit in a stage of the sample
        // workflow (e.g. an article written in the sample "Blog" category,
        // which uses that workflow) would vanish from the Articles list once
        // the stage is gone: the list INNER JOINs the workflow stage. Move
        // them to the default stage of the default article workflow first.
        if ($stageIds) {
            $q = $this->db->createQuery()
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__workflow_associations'))
                ->where($this->db->quoteName('stage_id') . ' IN (' . implode(',', $stageIds) . ')')
                ->where($this->db->quoteName('extension') . ' = ' . $this->db->quote('com_content.article'));
            $stranded = (int) $this->db->setQuery($q)->loadResult();

            $q = $this->db->createQuery()
                ->select($this->db->quoteName('s.id'))
                ->from($this->db->quoteName('#__workflow_stages', 's'))
                ->join('INNER', $this->db->quoteName('#__workflows', 'w'), $this->db->quoteName('w.id') . ' = ' . $this->db->quoteName('s.workflow_id'))
                ->where($this->db->quoteName('w.default') . ' = 1')
                ->where($this->db->quoteName('w.extension') . ' = ' . $this->db->quote('com_content.article'))
                ->where($this->db->quoteName('s.default') . ' = 1')
                ->where($this->db->quoteName('s.id') . ' NOT IN (' . implode(',', $stageIds) . ')');
            $defaultStage = (int) $this->db->setQuery($q, 0, 1)->loadResult();
            if ($defaultStage === 0 && $stranded > 0) {
                // Without a stage to move them to, the kept articles would
                // disappear from the Articles list. Stop; the caller rolls
                // the whole run back.
                throw new \RuntimeException('No default workflow stage to move ' . $stranded . ' kept article(s) to; nothing was removed.');
            }
            if ($defaultStage > 0) {
                $q = $this->db->createQuery()
                    ->update($this->db->quoteName('#__workflow_associations'))
                    ->set($this->db->quoteName('stage_id') . ' = ' . $defaultStage)
                    ->where($this->db->quoteName('stage_id') . ' IN (' . implode(',', $stageIds) . ')')
                    ->where($this->db->quoteName('extension') . ' = ' . $this->db->quote('com_content.article'));
                $this->db->setQuery($q)->execute();
                $moved = (int) $this->db->getAffectedRows();
                if ($moved > 0) {
                    $this->logger->info('move-stage', 'workflow_association', '', 'Kept articles moved to the default workflow stage', ['affected' => $moved, 'stage_id' => $defaultStage]);
                }
            }
        }

        // Kept categories that were set to use the sample workflow go back
        // to inheriting their workflow.
        foreach ($workflowIds as $wid) {
            $q = $this->db->createQuery()
                ->select($this->db->quoteName(['id', 'params']))
                ->from($this->db->quoteName('#__categories'))
                ->where($this->db->quoteName('extension') . ' = ' . $this->db->quote('com_content'))
                ->where($this->db->quoteName('params') . ' LIKE ' . $this->db->quote('%"workflow_id":"' . $wid . '"%'));
            foreach ($this->db->setQuery($q)->loadObjectList() ?: [] as $cat) {
                $params = json_decode((string) $cat->params, true) ?: [];
                if ((string) ($params['workflow_id'] ?? '') !== (string) $wid) {
                    continue;
                }
                $params['workflow_id'] = 'use_inherited';
                $u = $this->db->createQuery()
                    ->update($this->db->quoteName('#__categories'))
                    ->set($this->db->quoteName('params') . ' = ' . $this->db->quote(json_encode($params)))
                    ->where($this->db->quoteName('id') . ' = ' . (int) $cat->id);
                $this->db->setQuery($u)->execute();
                $this->logger->info('reset-workflow', 'category', (string) $cat->id, 'Category workflow set back to inherited');
            }
        }

        $names = array_merge(
            array_map(fn ($id) => 'com_content.workflow.' . $id, $this->ints($workflowIds)),
            array_map(fn ($id) => 'com_content.stage.' . $id, $this->ints($stageIds)),
            array_map(fn ($id) => 'com_content.transition.' . $id, $this->ints($transitionIds))
        );
        $this->deleteAssets($names);
    }

    /**
     * Rebuild lft/rgt for every nested-set table rows were removed from, the
     * same thing the "Rebuild" toolbar buttons in Joomla do.
     */
    public function rebuildTrees(): void
    {
        // #__assets is left alone: gaps in its lft/rgt are harmless, and a
        // full asset rebuild is slow on large sites.
        $map = [
            '#__categories' => \Joomla\CMS\Table\Category::class,
            '#__menu'       => \Joomla\CMS\Table\Menu::class,
        ];
        foreach (array_keys($this->dirtyTrees) as $table) {
            if ($table === '#__tags') {
                $class = '\\Joomla\\Component\\Tags\\Administrator\\Table\\TagTable';
                if (!class_exists($class)) {
                    continue;
                }
                $t = new $class($this->db);
            } else {
                $class = $map[$table];
                $t     = new $class($this->db);
            }
            // Nested::rebuild() caches the root id in a static shared by
            // every nested table, so look each tree's root up and pass it.
            $q = $this->db->createQuery()
                ->select($this->db->quoteName('id'))
                ->from($this->db->quoteName($table))
                ->where($this->db->quoteName('parent_id') . ' = 0');
            if ($table === '#__categories') {
                $q->where($this->db->quoteName('extension') . ' = ' . $this->db->quote('system'));
            }
            $rootId = (int) $this->db->setQuery($q, 0, 1)->loadResult();
            if ($rootId === 0) {
                throw new \RuntimeException('No root row found in ' . $table);
            }
            if ($t->rebuild($rootId) === false) {
                throw new \RuntimeException('Could not rebuild ' . $table);
            }
            $this->logger->info('rebuild', 'tree', '', $table);
        }
    }

    /**
     * Of the menu items about to be deleted, the ones that must stay: the
     * site's default ("All languages") home page, any other home page when
     * $keepLanguageHomes is set, and every item that still has a child the
     * user is keeping (deleting it would orphan the child). Applied until
     * nothing changes, so the ancestors of a kept child are kept too.
     *
     * @return array<int, string> id => reason
     */
    public function menuItemsToKeep(array $ids, bool $keepLanguageHomes): array
    {
        $ids = $this->ints($ids);
        if (!$ids) {
            return [];
        }
        $keep = [];
        $q = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'language']))
            ->from($this->db->quoteName('#__menu'))
            ->where($this->db->quoteName('id') . ' IN (' . implode(',', $ids) . ')')
            ->where($this->db->quoteName('home') . ' = 1');
        foreach ($this->db->setQuery($q)->loadObjectList() ?: [] as $row) {
            if ($row->language === '*' || $keepLanguageHomes) {
                $keep[(int) $row->id] = 'Home page';
            }
        }

        do {
            $deleting = array_diff($ids, array_keys($keep));
            if (!$deleting) {
                break;
            }
            $q = $this->db->createQuery()
                ->select('DISTINCT ' . $this->db->quoteName('parent_id'))
                ->from($this->db->quoteName('#__menu'))
                ->where($this->db->quoteName('parent_id') . ' IN (' . implode(',', $deleting) . ')')
                ->where($this->db->quoteName('id') . ' NOT IN (' . implode(',', $deleting) . ')');
            $parents = array_map('intval', $this->db->setQuery($q)->loadColumn() ?: []);
            foreach ($parents as $pid) {
                $keep[$pid] = 'Has menu items you chose to keep';
            }

            // A menu alias item that stays must keep the item it points to.
            $q = $this->db->createQuery()
                ->select($this->db->quoteName('params'))
                ->from($this->db->quoteName('#__menu'))
                ->where($this->db->quoteName('type') . ' = ' . $this->db->quote('alias'))
                ->where($this->db->quoteName('client_id') . ' = 0')
                ->where($this->db->quoteName('id') . ' NOT IN (' . implode(',', array_diff($ids, array_keys($keep)) ?: [0]) . ')');
            $deletingSet = array_flip(array_diff($ids, array_keys($keep)));
            foreach ($this->db->setQuery($q)->loadColumn() ?: [] as $json) {
                $target = (int) ((json_decode((string) $json, true) ?: [])['aliasoptions'] ?? 0);
                if ($target > 0 && isset($deletingSet[$target])) {
                    $keep[$target] = 'A menu alias you chose to keep points to it';
                    $parents[]     = $target;
                }
            }
        } while ($parents);

        return $keep;
    }

    /**
     * Article and category ids that site menu items link to (com_content
     * article / category views). Deleting one of those would turn the menu
     * item, possibly the home page, into a "not found" page.
     *
     * @return array{article: array<int,bool>, category: array<int,bool>}
     */
    public static function linkedContentIds(DatabaseInterface $db, array $excludeMenuIds = []): array
    {
        $q = $db->createQuery()
            ->select($db->quoteName(['id', 'link']))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('link') . ' LIKE ' . $db->quote('index.php?option=com_content&view=%'));
        $exclude = array_flip(array_map('intval', $excludeMenuIds));
        $linked  = ['article' => [], 'category' => []];
        foreach ($db->setQuery($q)->loadObjectList() ?: [] as $row) {
            if (isset($exclude[(int) $row->id])) {
                continue;
            }
            parse_str((string) parse_url((string) $row->link, PHP_URL_QUERY), $vars);
            $id = (int) ($vars['id'] ?? 0);
            if ($id > 0 && in_array($vars['view'] ?? '', ['article', 'category'], true)) {
                $linked[$vars['view']][$id] = true;
            }
        }
        return $linked;
    }

    /**
     * Of the tags about to be deleted, the ones that must stay because a tag
     * the user is keeping sits below them (and their ancestors in turn).
     *
     * @return array<int, bool>
     */
    public function tagsToKeep(array $ids): array
    {
        $ids  = $this->ints($ids);
        $keep = [];
        while ($ids) {
            $deleting = array_diff($ids, array_keys($keep));
            if (!$deleting) {
                break;
            }
            $q = $this->db->createQuery()
                ->select('DISTINCT ' . $this->db->quoteName('parent_id'))
                ->from($this->db->quoteName('#__tags'))
                ->where($this->db->quoteName('parent_id') . ' IN (' . implode(',', $deleting) . ')')
                ->where($this->db->quoteName('id') . ' NOT IN (' . implode(',', $deleting) . ')');
            $parents = array_map('intval', $this->db->setQuery($q)->loadColumn() ?: []);
            if (!$parents) {
                break;
            }
            foreach ($parents as $pid) {
                $keep[$pid] = true;
            }
        }
        return $keep;
    }

    /**
     * True when a menu module that is not being removed shows this menu
     * (the site's own module, or a sample one the user kept).
     */
    public function menuTypeShownByKeptModule(string $menutype, array $removingModuleIds): bool
    {
        $q = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'params']))
            ->from($this->db->quoteName('#__modules'))
            ->where($this->db->quoteName('module') . ' = ' . $this->db->quote('mod_menu'))
            ->where($this->db->quoteName('client_id') . ' = 0')
            ->where($this->db->quoteName('published') . ' >= 0');
        $removing = array_flip($this->ints($removingModuleIds));
        foreach ($this->db->setQuery($q)->loadObjectList() ?: [] as $row) {
            if (isset($removing[(int) $row->id])) {
                continue;
            }
            $params = json_decode((string) $row->params, true) ?: [];
            if ((string) ($params['menutype'] ?? '') === $menutype) {
                return true;
            }
        }
        return false;
    }

    /**
     * Selected categories ordered deepest first, so a child is removed before
     * its parent is checked for being empty.
     */
    public function deepestFirst(array $categories): array
    {
        $ids = $this->ints(array_column($categories, 'id'));
        if (!$ids) {
            return $categories;
        }
        $q = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'level']))
            ->from($this->db->quoteName('#__categories'))
            ->where($this->db->quoteName('id') . ' IN (' . implode(',', $ids) . ')');
        $levels = $this->db->setQuery($q)->loadAssocList('id', 'level') ?: [];
        usort($categories, fn ($a, $b) => ((int) ($levels[$b['id']] ?? 0)) <=> ((int) ($levels[$a['id']] ?? 0)));
        return $categories;
    }

    /** True when the module is a menu module whose menu still exists. */
    public function menuModuleShowsKeptMenu(int $moduleId): bool
    {
        $q = $this->db->createQuery()
            ->select($this->db->quoteName(['module', 'params']))
            ->from($this->db->quoteName('#__modules'))
            ->where($this->db->quoteName('id') . ' = ' . (int) $moduleId);
        $row = $this->db->setQuery($q)->loadObject();
        if (!$row || $row->module !== 'mod_menu') {
            return false;
        }
        $params   = json_decode((string) $row->params, true) ?: [];
        $menutype = (string) ($params['menutype'] ?? '');
        if ($menutype === '') {
            return false;
        }
        $q = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__menu_types'))
            ->where($this->db->quoteName('menutype') . ' = ' . $this->db->quote($menutype));
        return (int) $this->db->setQuery($q)->loadResult() > 0;
    }

    /** True when a field still has a value on any article (i.e. one being kept). */
    public function fieldStillInUse(int $id): bool
    {
        $q = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__fields_values'))
            ->where($this->db->quoteName('field_id') . ' = ' . (int) $id);
        return (int) $this->db->setQuery($q)->loadResult() > 0;
    }

    /** True when a field group still holds fields. */
    public function fieldGroupStillInUse(int $id): bool
    {
        $q = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__fields'))
            ->where($this->db->quoteName('group_id') . ' = ' . (int) $id);
        return (int) $this->db->setQuery($q)->loadResult() > 0;
    }

    /** True when the workflow is the site's default article workflow. */
    public function workflowIsDefault(int $id): bool
    {
        $q = $this->db->createQuery()
            ->select($this->db->quoteName('default'))
            ->from($this->db->quoteName('#__workflows'))
            ->where($this->db->quoteName('id') . ' = ' . (int) $id);
        return (int) $this->db->setQuery($q)->loadResult() === 1;
    }

    /**
     * Every stage or transition of the given workflows, so they are removed
     * together with their workflow and never on their own.
     *
     * @return array<int, array{id:int, title:string}>
     */
    public function workflowChildren(string $table, array $workflowIds): array
    {
        $workflowIds = $this->ints($workflowIds);
        if (!$workflowIds) {
            return [];
        }
        $q = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'title']))
            ->from($this->db->quoteName($table))
            ->where($this->db->quoteName('workflow_id') . ' IN (' . implode(',', $workflowIds) . ')');
        return array_map(
            fn ($r) => ['id' => (int) $r->id, 'title' => (string) $r->title],
            $this->db->setQuery($q)->loadObjectList() ?: []
        );
    }

    /**
     * True when a category still holds articles or sub-categories, i.e.
     * deleting it would orphan content the user is keeping.
     */
    public function categoryStillInUse(int $id): bool
    {
        $q = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__content'))
            ->where($this->db->quoteName('catid') . ' = ' . (int) $id);
        if ((int) $this->db->setQuery($q)->loadResult() > 0) {
            return true;
        }
        $q = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__categories'))
            ->where($this->db->quoteName('parent_id') . ' = ' . (int) $id);
        return (int) $this->db->setQuery($q)->loadResult() > 0;
    }

    /** True when a menu type still has menu items in it. */
    public function menuTypeStillInUse(string $menutype): bool
    {
        $q = $this->db->createQuery()
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__menu'))
            ->where($this->db->quoteName('menutype') . ' = ' . $this->db->quote($menutype))
            ->where($this->db->quoteName('client_id') . ' = 0');
        return (int) $this->db->setQuery($q)->loadResult() > 0;
    }

    private function deleteAssets(array $names): void
    {
        if (!$names) {
            return;
        }
        $this->deleteWhere(
            '#__assets',
            $this->db->quoteName('name') . ' IN (' . implode(',', array_map([$this->db, 'quote'], $names)) . ')',
            'asset'
        );
    }

    private function deleteWhere(string $table, string $where, string $logType): void
    {
        $this->run('DELETE FROM ' . $this->db->quoteName($table) . ' WHERE ' . $where, $logType, $table);
    }

    /**
     * Errors are not caught here: the whole removal runs in one database
     * transaction and is rolled back by the caller if any step fails, so a
     * half-cleaned article (no tags, no workflow association) is never left
     * behind.
     */
    private function run(string $sql, string $logType, string $table): void
    {
        $this->db->setQuery($sql)->execute();
        $affected = (int) $this->db->getAffectedRows();
        if ($affected > 0) {
            $this->logger->info('bulk-delete', $logType, '', $table . ' rows', ['affected' => $affected]);
        }
    }

    private function ints(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), fn ($i) => $i > 0)));
    }

    private function quotedStrings(array $ids): string
    {
        return implode(',', array_map(fn ($i) => $this->db->quote((string) $i), $ids));
    }
}
