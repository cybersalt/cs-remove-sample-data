<?php
/**
 * @package    Cybersalt.Component.Removesampledata
 * @copyright  Copyright (C) 2026 Cybersalt. All rights reserved.
 * @license    GNU General Public License version 2 or later
 */

namespace Cybersalt\Component\Removesampledata\Administrator\Service;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

class MultilangRemover
{
    private DatabaseInterface $db;
    private ActionLogger $logger;

    public function __construct(DatabaseInterface $db, ActionLogger $logger)
    {
        $this->db     = $db;
        $this->logger = $logger;
    }

    /**
     * @param array $selected      Filtered detection result
     * @param bool  $disableFilter Whether to disable plg_system_languagefilter
     * @param bool  $restoreMenu   Whether to republish the main menu module
     */
    public function remove(array $selected, bool $disableFilter, bool $restoreMenu): array
    {
        $counts = ['removed' => 0, 'failed' => 0, 'skipped' => 0];
        $this->logger->info('start', 'multilang', '', 'Multilingual sample data removal started');

        // Disable language filter plugin (if asked).
        if ($disableFilter && !empty($selected['languagefilter']['enabled'])) {
            $this->setExtensionEnabled((int) $selected['languagefilter']['extension_id'], 0, 'plg_system_languagefilter');
        }

        $cleaner = new RelatedRowsCleaner($this->db, $this->logger);
        $ids     = fn (string $group) => array_map(fn ($i) => (int) $i['id'], $selected[$group] ?? []);

        // Menu items (homes + per-lang items) — must precede menu-type deletion.
        // The site's "All languages" home page always stays. A language's own
        // home page only goes when the Language Filter is (being) switched
        // off: with the filter on, every content language needs one.
        $filterStaysOn = !empty($selected['languagefilter']['enabled']) && !$disableFilter;
        $keepItems     = $cleaner->menuItemsToKeep($ids('menu_items'), $filterStaysOn);
        $menuItems     = [];
        foreach ($selected['menu_items'] ?? [] as $item) {
            if (isset($keepItems[(int) $item['id']])) {
                $reason = $keepItems[(int) $item['id']];
                if ($reason === 'Home page' && $filterStaysOn) {
                    $reason = 'Home page of a language while the Language Filter stays on';
                }
                $this->logger->warning('skip', 'menu_item', (string) $item['id'], $item['title'], $reason);
                $counts['skipped']++;
                continue;
            }
            $menuItems[] = $item;
        }
        $cleaner->beforeMenuItems(array_column($menuItems, 'id'));
        foreach ($menuItems as $item) {
            $this->deleteRow('#__menu', 'id', (int) $item['id'], $item['title'], 'menu_item', $counts);
        }

        // Per-language menu types, once empty.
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

        // Modules: language switcher + per-language menu modules. A menu
        // module stays while the menu it shows is still there.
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

        // Per-language articles (associations scoped to com_content.item),
        // unless a remaining menu item links to them.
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

        // Per-language categories, unless they still hold content being kept
        // or a remaining menu item (e.g. a kept language home page) links to them.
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

        $cleaner->rebuildTrees();

        // Restore main menu module if asked.
        if ($restoreMenu && !empty($selected['main_menu_module']['present']) && (int) $selected['main_menu_module']['published'] === 0) {
            $this->setModulePublished((int) $selected['main_menu_module']['id'], 1, (string) $selected['main_menu_module']['title']);
        }

        $this->logger->success('finish', 'multilang', '', 'Multilingual sample data removal complete', $counts);
        return $counts;
    }

    /**
     * Errors are not caught: the caller runs the removal in one database
     * transaction and rolls it all back if any step fails.
     */
    private function setExtensionEnabled(int $extensionId, int $enabled, string $label): void
    {
        $query = $this->db->createQuery()
            ->update($this->db->quoteName('#__extensions'))
            ->set($this->db->quoteName('enabled') . ' = ' . (int) $enabled)
            ->where($this->db->quoteName('extension_id') . ' = ' . (int) $extensionId);
        $this->db->setQuery($query)->execute();
        $this->logger->success(
            $enabled ? 'enable-plugin' : 'disable-plugin',
            'plugin',
            (string) $extensionId,
            $label
        );
    }

    private function setModulePublished(int $moduleId, int $published, string $label): void
    {
        $query = $this->db->createQuery()
            ->update($this->db->quoteName('#__modules'))
            ->set($this->db->quoteName('published') . ' = ' . (int) $published)
            ->where($this->db->quoteName('id') . ' = ' . (int) $moduleId);
        $this->db->setQuery($query)->execute();
        $this->logger->success('republish-module', 'module', (string) $moduleId, $label);
    }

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
