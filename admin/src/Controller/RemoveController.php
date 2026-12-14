<?php
/**
 * @package    Cybersalt.Component.Removesampledata
 * @copyright  Copyright (C) 2026 Cybersalt. All rights reserved.
 * @license    GNU General Public License version 2 or later
 */

namespace Cybersalt\Component\Removesampledata\Administrator\Controller;

\defined('_JEXEC') or die;

use Cybersalt\Component\Removesampledata\Administrator\Helper\PermissionHelper;
use Cybersalt\Component\Removesampledata\Administrator\Service\ActionLogger;
use Cybersalt\Component\Removesampledata\Administrator\Service\BlogDetector;
use Cybersalt\Component\Removesampledata\Administrator\Service\BlogRemover;
use Cybersalt\Component\Removesampledata\Administrator\Service\MultilangDetector;
use Cybersalt\Component\Removesampledata\Administrator\Service\MultilangRemover;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

class RemoveController extends BaseController
{
    public function execute($task)
    {
        return parent::execute($task);
    }

    /**
     * A removal only runs from a POST carrying Joomla's form token. The scan
     * page fetches a fresh token right before it submits (see admin.js), so a
     * rotated session does not lock the user out. Before 1.2.0 a same-host
     * Origin/Referer was accepted in place of the token, which let a link or
     * image on the site itself start a removal.
     */
    private function verifySubmission(): void
    {
        if (strtoupper($this->app->getInput()->getMethod()) !== 'POST') {
            throw new \Joomla\CMS\Access\Exception\NotAllowed(Text::_('JINVALID_TOKEN'), 403);
        }
        $this->checkToken('post');
    }

    public function run(): void
    {
        PermissionHelper::requireRemove();
        $this->verifySubmission();

        $input        = $this->app->getInput();
        $kind         = $input->getCmd('kind', '');
        $confirmed    = (int) $input->getInt('confirm_remove', 0) === 1;
        $params       = \Joomla\CMS\Component\ComponentHelper::getParams('com_removesampledata');
        $db           = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

        if (!$confirmed) {
            $this->app->enqueueMessage(Text::_('COM_REMOVESAMPLEDATA_ERROR_CONFIRM'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_removesampledata&view=dashboard', false));
            return;
        }

        if (!in_array($kind, ['blog', 'multilang'], true)) {
            $this->app->enqueueMessage(Text::_('COM_REMOVESAMPLEDATA_ERROR_BAD_KIND'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_removesampledata&view=dashboard', false));
            return;
        }

        $logger = new ActionLogger($db, $kind);

        // Apply the "Log retention" option: drop entries older than N days.
        $retention = (int) $params->get('log_retention_days', 90);
        if ($retention > 0) {
            try {
                $cutoff = Factory::getDate('-' . $retention . ' days')->toSql();
                $db->setQuery(
                    $db->createQuery()
                        ->delete($db->quoteName('#__removesampledata_log'))
                        ->where($db->quoteName('created') . ' < ' . $db->quote($cutoff))
                )->execute();
            } catch (\Throwable $e) {
                // Pruning the log must never block a removal.
            }
        }

        // The scan view posts remove[<group>][] = id for items the user ticked
        // for removal. Anything NOT ticked stays on the site.
        $toRemove = $input->get('remove', [], 'array');

        // Everything below runs in one transaction: if any delete fails, the
        // site is left exactly as it was rather than half cleaned.
        $db->transactionStart();
        try {
            if ($kind === 'blog') {
                $detector = new BlogDetector($db);
                $detected = $detector->detect();
                $selected = $this->filterByRemove($detected, $toRemove);
                $remover  = new BlogRemover($db, $logger);
                $counts   = $remover->remove($selected);
            } else {
                $detector = new MultilangDetector($db);
                $detected = $detector->detect();
                $selected = $this->filterByRemove($detected, $toRemove);
                // An unticked checkbox is simply absent from the POST, so the default
                // must be 0 (before 1.1.0 it was 1, which ignored the switch).
                $disableFilter = (bool) $input->getInt('disable_languagefilter', 0);
                $restoreMenu   = (bool) $params->get('restore_main_menu_module', 1);
                $remover  = new MultilangRemover($db, $logger);
                $counts   = $remover->remove($selected, $disableFilter, $restoreMenu);
            }
            $db->transactionCommit();
            // Rows were changed with plain SQL, so drop the cached plugin and
            // module lists; otherwise a disabled Language Filter or a deleted
            // module keeps working until the cache expires.
            foreach (['com_plugins', 'com_modules', 'mod_menu', 'com_menus'] as $group) {
                try {
                    Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)
                        ->createCacheController('callback', ['defaultgroup' => $group, 'cachebase' => $this->app->get('cache_path', JPATH_CACHE)])
                        ->clean($group);
                } catch (\Throwable $ignored) {
                    // A stale cache is not worth failing a finished removal for.
                }
            }
            $this->app->setUserState('com_removesampledata.last_run', [
                'kind'   => $kind,
                'run_id' => $logger->getRunId(),
                'counts' => $counts,
            ]);
            $this->setRedirect(Route::_('index.php?option=com_removesampledata&view=result', false));
        } catch (\Throwable $e) {
            $rolledBack = true;
            try {
                $db->transactionRollback();
            } catch (\Throwable $ignored) {
                $rolledBack = false;
            }
            // Logged after the rollback so this entry is kept.
            $logger->error(
                'exception',
                $kind,
                '',
                $rolledBack
                    ? 'Removal stopped and rolled back; nothing was removed'
                    : 'Removal stopped and could NOT be rolled back; it may be partly done. Restore your backup.',
                $e->getMessage()
            );
            // Escape the exception message before interpolating into a flash
            // message — Joomla renders messages as HTML, and exception
            // strings can carry attacker-influenced content via DB errors
            // echoing item titles.
            $safeMessage = htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $this->app->enqueueMessage(Text::sprintf($rolledBack ? 'COM_REMOVESAMPLEDATA_ERROR_FAILED' : 'COM_REMOVESAMPLEDATA_ERROR_FAILED_NO_ROLLBACK', $safeMessage), 'error');
            $this->setRedirect(Route::_('index.php?option=com_removesampledata&view=dashboard', false));
        }
    }

    private function filterByRemove(array $detected, array $toRemove): array
    {
        $selected = [];
        foreach ($detected as $group => $items) {
            if (!is_array($items) || ($items !== [] && !array_is_list($items))) {
                // Non-list payload (e.g. multilang's languagefilter / main_menu_module
                // metadata) gets passed through untouched — the remover needs it.
                // Before 1.1.0 these associative arrays were treated as item
                // lists and emptied, so the Language Filter plugin was never
                // disabled and the main menu module never republished.
                $selected[$group] = $items;
                continue;
            }
            $removeIds = isset($toRemove[$group]) ? array_map('strval', (array) $toRemove[$group]) : [];
            $selected[$group] = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = isset($item['id']) ? (string) $item['id'] : '';
                if ($id === '' || !in_array($id, $removeIds, true)) {
                    continue;
                }
                $selected[$group][] = $item;
            }
        }
        return $selected;
    }
}
