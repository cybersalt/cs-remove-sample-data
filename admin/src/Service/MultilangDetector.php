<?php
/**
 * @package    Cybersalt.Component.Removesampledata
 * @copyright  Copyright (C) 2026 Cybersalt. All rights reserved.
 * @license    GNU General Public License version 2 or later
 */

namespace Cybersalt\Component\Removesampledata\Administrator\Service;

\defined('_JEXEC') or die;

use Joomla\Database\DatabaseInterface;

class MultilangDetector
{
    private DatabaseInterface $db;

    public function __construct(DatabaseInterface $db)
    {
        $this->db = $db;
    }

    public function detect(): array
    {
        // The multilang sample-data plugin's signature artefact is the set of
        // per-language menutypes named exactly 'mainmenu-{lang}'. If none of
        // those exist, the site doesn't have multilang sample data — even if
        // there ARE other per-language items present (e.g. the blog sample
        // data, when reinstalled on a site with multilingual content
        // languages still configured, creates blog categories/articles with
        // '-{lang}' suffixes in their aliases, which is NOT multilang sample
        // data — those belong to the Blog scan).
        $menuTypes = $this->findMenuTypes();
        if (!$menuTypes) {
            return [
                'menu_types'       => [],
                'menu_items'       => [],
                'modules'          => [],
                'categories'       => [],
                'articles'         => [],
                'associations'     => [],
                'languagefilter'   => ['present' => false, 'enabled' => false, 'extension_id' => 0],
                'main_menu_module' => ['present' => false, 'published' => 1, 'id' => 0],
            ];
        }

        $menuItems = $this->findMenuItems($menuTypes);

        // The plugin's per-language category is the one its language home
        // page links to; only those (and the articles in them) are looked at.
        $homeCatIds = [];
        foreach ($menuItems as $item) {
            if (!empty($item['home']) && empty($item['edited'])) {
                parse_str((string) parse_url((string) ($item['link'] ?? ''), PHP_URL_QUERY), $vars);
                if (($vars['view'] ?? '') === 'category' && (int) ($vars['id'] ?? 0) > 0) {
                    $homeCatIds[] = (int) $vars['id'];
                }
            }
        }

        $result = [
            'menu_types'           => $menuTypes,
            'menu_items'           => $menuItems,
            'modules'              => $this->findModules(array_column(array_filter($menuTypes, fn ($m) => empty($m['edited'])), 'menutype')),
            'categories'           => $categories = $this->findCategories($homeCatIds),
            'articles'             => $this->findArticles(array_column($categories, 'id')),
            'associations'         => $this->findAssociationGroups(),
            'languagefilter'       => $this->getLanguageFilterStatus(),
            'main_menu_module'     => $this->getMainMenuModuleState(),
        ];

        // A menu that keeps items keeps its menu module too.
        $keptMenus = [];
        foreach ($menuItems as $item) {
            if (!empty($item['edited'])) {
                $keptMenus[$item['menutype']] = true;
            }
        }
        foreach (['menu_types', 'modules'] as $group) {
            foreach ($result[$group] as &$item) {
                if (isset($keptMenus[$item['menutype'] ?? ''])) {
                    $item['edit_reasons'][] = 'menu-kept';
                    $item['edited']         = true;
                }
            }
            unset($item);
        }
        // The "Disable the Language Filter" switch starts on only when the
        // scan found nothing but untouched sample data. If anything looks
        // like the site's own multilingual setup, the admin decides.
        $result['languagefilter']['suggest_disable'] = !empty($result['languagefilter']['enabled'])
            && $this->summary($result)['edited'] === 0;
        return $result;
    }

    public function summary(array $detected): array
    {
        $count  = 0;
        $edited = 0;
        foreach (['menu_types', 'menu_items', 'modules', 'categories', 'articles'] as $k) {
            foreach ($detected[$k] ?? [] as $item) {
                $count++;
                if (!empty($item['edited'])) {
                    $edited++;
                }
            }
        }
        if (!empty($detected['languagefilter']['enabled'])) {
            $count++;
        }
        return ['total' => $count, 'edited' => $edited];
    }

    /** Content language codes on this site, e.g. ['en-GB', 'fr-FR']. */
    private function contentLanguages(): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('lang_code'))
            ->from($this->db->quoteName('#__languages'));
        return array_values(array_filter(array_map('strval', $this->db->setQuery($query)->loadColumn() ?: [])));
    }

    private function findMenuTypes(): array
    {
        // The plugin names each menu exactly "mainmenu-<lang code in lower
        // case>" with the title "Main Menu (<lang code>)", one per content
        // language. Any other "mainmenu-..." menu is the site's own.
        $expected = [];
        foreach ($this->contentLanguages() as $code) {
            $expected[SampleDataInventory::MULTILANG_MENUTYPE_PREFIX . strtolower($code)] = 'Main Menu (' . $code . ')';
        }
        if (!$expected) {
            return [];
        }
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'menutype', 'title']))
            ->from($this->db->quoteName('#__menu_types'))
            ->where($this->db->quoteName('menutype') . ' IN (' . implode(',', array_map([$this->db, 'quote'], array_keys($expected))) . ')');

        $rows = $this->db->setQuery($query)->loadObjectList() ?: [];
        $items = [];
        foreach ($rows as $row) {
            if (!isset($expected[$row->menutype])) {
                // The IN() match is case-insensitive in MySQL; the plugin's is not.
                continue;
            }
            $reasons = $row->title === $expected[$row->menutype] ? [] : ['title-modified'];
            $items[] = [
                'id'           => (int) $row->id,
                'menutype'     => $row->menutype,
                'title'        => $row->title,
                'edited'       => !empty($reasons),
                'edit_reasons' => $reasons,
            ];
        }
        return $items;
    }

    private function findMenuItems(array $menuTypes): array
    {
        // The plugin puts exactly two items in each of its menus: the
        // language's home page (alias "home_<lang>") and an "All categories"
        // page (alias "allcategories_<lang>"). Anything else in the menu was
        // added by the site and is flagged, and so is every item in a menu
        // whose title has been changed.
        if (!$menuTypes) {
            return [];
        }
        $menuEdited = array_column($menuTypes, 'edited', 'menutype');

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'menutype', 'title', 'alias', 'home', 'language', 'link']))
            ->from($this->db->quoteName('#__menu'))
            ->where($this->db->quoteName('client_id') . ' = 0')
            ->where($this->db->quoteName('menutype') . ' IN (' . implode(',', array_map([$this->db, 'quote'], array_keys($menuEdited))) . ')');

        $rows = $this->db->setQuery($query)->loadObjectList() ?: [];
        $items = [];
        foreach ($rows as $row) {
            $lc      = strtolower((string) $row->language);
            $alias   = strtolower((string) $row->alias);
            $reasons = [];
            if (!empty($menuEdited[$row->menutype])) {
                $reasons[] = 'menu-not-sample';
            }
            // The plugin passes "home_en-GB"; Joomla's alias filter turns
            // that into "home-en-gb" unless Unicode aliases are on.
            $sampleAliases = [];
            foreach ([SampleDataInventory::MULTILANG_HOME_ALIAS_PREFIX, SampleDataInventory::MULTILANG_ALLCATS_ALIAS_PREFIX] as $prefix) {
                $sampleAliases[] = $prefix . $lc;
                $sampleAliases[] = rtrim($prefix, '_') . '-' . $lc;
            }
            if ($lc === '' || $lc === '*' || !in_array($alias, $sampleAliases, true)) {
                $reasons[] = 'not-sample-item';
            }
            $items[] = [
                'id'           => (int) $row->id,
                'title'        => $row->title,
                'alias'        => $row->alias,
                'menutype'     => $row->menutype,
                'home'         => (int) $row->home,
                'language'     => $row->language,
                'link'         => (string) $row->link,
                'edited'       => !empty($reasons),
                'edit_reasons' => $reasons,
            ];
        }
        return $items;
    }

    private function findModules(array $sampleMenutypes): array
    {
        // The multilingual plugin creates one "Language Switcher" module
        // (mod_languages, language "*") and one "Main menu <lang>" mod_menu
        // module per language that shows the matching mainmenu-<lang> menu.
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'title', 'module', 'position', 'language', 'client_id', 'params']))
            ->from($this->db->quoteName('#__modules'))
            ->where($this->db->quoteName('module') . ' IN (' . $this->db->quote(SampleDataInventory::MULTILANG_LANGSWITCH_ELEMENT) . ',' . $this->db->quote('mod_menu') . ')')
            ->where($this->db->quoteName('client_id') . ' = 0');

        $rows          = $this->db->setQuery($query)->loadObjectList() ?: [];
        $sampleTypeSet = array_flip($sampleMenutypes);
        $items         = [];
        foreach ($rows as $row) {
            $reasons = [];
            if ($row->module === SampleDataInventory::MULTILANG_LANGSWITCH_ELEMENT) {
                if ($row->language !== '*') {
                    continue;
                }
                $kind = 'language-switcher';
                // A site's own switcher normally has its own title; only the
                // plugin's default title counts as pristine.
                if ($row->title !== 'Language Switcher') {
                    $reasons[] = 'title-modified';
                }
                if ($row->position !== SampleDataInventory::MULTILANG_LANGSWITCH_POSITION) {
                    $reasons[] = 'not-sample-position';
                }
            } else {
                $params   = json_decode((string) $row->params, true) ?: [];
                $menutype = (string) ($params['menutype'] ?? '');
                if ($row->language === '*' || !isset($sampleTypeSet[$menutype])) {
                    continue;
                }
                $kind = 'language-menu';
                if ($row->title !== 'Main menu ' . $row->language) {
                    $reasons[] = 'title-modified';
                }
            }
            $items[] = [
                'id'           => (int) $row->id,
                'title'        => $row->title,
                'module'       => $row->module,
                'position'     => $row->position,
                'language'     => $row->language,
                'kind'         => $kind,
                'menutype'     => $kind === 'language-menu' ? $menutype : null,
                'edited'       => !empty($reasons),
                'edit_reasons' => $reasons,
            ];
        }
        return $items;
    }

    /**
     * Only the categories the plugin's language home pages link to are
     * looked at. A category that has lost the plugin's " (xx-xx)" title or
     * "-xx-xx" alias ending is flagged.
     */
    private function findCategories(array $homeCatIds): array
    {
        $homeCatIds = array_values(array_unique(array_filter(array_map('intval', $homeCatIds))));
        if (!$homeCatIds) {
            return [];
        }
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'title', 'alias', 'language']))
            ->from($this->db->quoteName('#__categories'))
            ->where($this->db->quoteName('extension') . ' = ' . $this->db->quote('com_content'))
            ->where($this->db->quoteName('id') . ' IN (' . implode(',', $homeCatIds) . ')');

        $rows = $this->db->setQuery($query)->loadObjectList() ?: [];
        $items = [];
        foreach ($rows as $row) {
            $reasons = $this->aliasEndsWithLang((string) $row->alias, (string) $row->language)
                && $this->titleEndsWithLang((string) $row->title, (string) $row->language) ? [] : ['title-modified'];
            $items[] = [
                'id'           => (int) $row->id,
                'title'        => $row->title,
                'alias'        => $row->alias,
                'language'     => $row->language,
                'edited'       => !empty($reasons),
                'edit_reasons' => $reasons,
            ];
        }
        return $items;
    }

    /**
     * The plugin puts one article in each per-language category. Every
     * article in those categories is listed; one without the plugin's
     * " (xx-xx)" title and "-xx-xx" alias ending is flagged.
     */
    private function findArticles(array $sampleCatIds): array
    {
        $sampleCatIds = array_values(array_filter(array_map('intval', $sampleCatIds)));
        if (!$sampleCatIds) {
            return [];
        }
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'title', 'alias', 'language', 'catid']))
            ->from($this->db->quoteName('#__content'))
            ->where($this->db->quoteName('catid') . ' IN (' . implode(',', $sampleCatIds) . ')');

        $rows = $this->db->setQuery($query)->loadObjectList() ?: [];
        $items = [];
        foreach ($rows as $row) {
            $reasons = $this->aliasEndsWithLang((string) $row->alias, (string) $row->language)
                && $this->titleEndsWithLang((string) $row->title, (string) $row->language) ? [] : ['title-modified'];
            $items[] = [
                'id'           => (int) $row->id,
                'title'        => $row->title,
                'alias'        => $row->alias,
                'language'     => $row->language,
                'edited'       => !empty($reasons),
                'edit_reasons' => $reasons,
            ];
        }
        return $items;
    }

    private function titleEndsWithLang(string $title, string $language): bool
    {
        $lc = strtolower($language);
        return $lc !== '' && $lc !== '*' && str_ends_with(strtolower($title), ' (' . $lc . ')');
    }

    private function aliasEndsWithLang(string $alias, string $language): bool
    {
        $lc = strtolower($language);
        if ($lc === '' || $lc === '*') {
            return false;
        }
        return str_ends_with($alias, '-' . $lc) || str_ends_with($alias, '_' . $lc);
    }

    private function findAssociationGroups(): array
    {
        // Count associations linking the items we'd be removing — informational only;
        // associations row deletion is cascaded by Joomla on item delete in most paths.
        $query = $this->db->createQuery()
            ->select('COUNT(*) AS total')
            ->from($this->db->quoteName('#__associations'));
        $row = $this->db->setQuery($query)->loadObject();
        return [
            ['type' => 'all-associations', 'count' => (int) ($row->total ?? 0)],
        ];
    }

    private function getLanguageFilterStatus(): array
    {
        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['extension_id', 'enabled']))
            ->from($this->db->quoteName('#__extensions'))
            ->where($this->db->quoteName('type') . ' = ' . $this->db->quote('plugin'))
            ->where($this->db->quoteName('element') . ' = ' . $this->db->quote(SampleDataInventory::MULTILANG_LANGUAGEFILTER_PLUGIN))
            ->where($this->db->quoteName('folder') . ' = ' . $this->db->quote('system'));
        $row = $this->db->setQuery($query)->loadObject();
        if (!$row) {
            return ['present' => false, 'enabled' => false, 'extension_id' => 0];
        }
        return [
            'present'      => true,
            'enabled'      => (int) $row->enabled === 1,
            'extension_id' => (int) $row->extension_id,
        ];
    }

    /**
     * The plugin unpublishes the menu module (position sidebar-right, all
     * languages) that shows the menu holding the site's "All languages" home
     * page. Only that module is offered for republishing.
     */
    private function getMainMenuModuleState(): array
    {
        $none = ['present' => false, 'published' => 0, 'id' => 0];

        $query = $this->db->createQuery()
            ->select($this->db->quoteName('menutype'))
            ->from($this->db->quoteName('#__menu'))
            ->where($this->db->quoteName('client_id') . ' = 0')
            ->where($this->db->quoteName('home') . ' = 1')
            ->where($this->db->quoteName('language') . ' = ' . $this->db->quote('*'));
        $homeMenutype = (string) $this->db->setQuery($query, 0, 1)->loadResult();
        if ($homeMenutype === '') {
            return $none;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'title', 'published', 'params']))
            ->from($this->db->quoteName('#__modules'))
            ->where($this->db->quoteName('module') . ' = ' . $this->db->quote('mod_menu'))
            ->where($this->db->quoteName('client_id') . ' = 0')
            ->where($this->db->quoteName('language') . ' = ' . $this->db->quote('*'))
            ->where($this->db->quoteName('position') . ' = ' . $this->db->quote(SampleDataInventory::MULTILANG_LANGSWITCH_POSITION))
            ->order($this->db->quoteName('id'));
        foreach ($this->db->setQuery($query)->loadObjectList() ?: [] as $row) {
            $params = json_decode((string) $row->params, true) ?: [];
            if ((string) ($params['menutype'] ?? '') !== $homeMenutype) {
                continue;
            }
            return [
                'present'   => true,
                'published' => (int) $row->published,
                'id'        => (int) $row->id,
                'title'     => $row->title,
            ];
        }
        return $none;
    }
}
