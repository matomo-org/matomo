<?php

/**
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

declare(strict_types=1);

namespace Piwik\Plugins\Comments;

use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Plugins\Comments\Dao\CommentDao;
use Piwik\Plugins\Comments\Dao\ReactionDao;
use Piwik\Plugins\Comments\Dao\WatchDao;

/**
 * Threaded comments on objects of a website (insights first). Other plugins register what can be commented on with
 * the `Comments.addReferenceTypes` event and show a conversation with the `CommentThread` Vue component.
 */
class Comments extends \Piwik\Plugin
{
    public function registerEvents()
    {
        return [
            'AssetManager.getStylesheetFiles' => 'getStylesheetFiles',
            'Translate.getClientSideTranslationKeys' => 'getClientSideTranslationKeys',
            'SitesManager.deleteSite.end' => 'onSiteDeleted',
            'UsersManager.deleteUser' => 'onUserDeleted',
            'Db.getTablesInstalled' => 'getTablesInstalled',
        ];
    }

    public function install()
    {
        foreach ($this->daos() as $dao) {
            $dao->install();
        }
    }

    /**
     * While deactivated the plugin got no events: apply the website and user deletions that happened meanwhile, so a
     * user created later with a deleted user's login doesn't become the author of their comments.
     */
    public function activate()
    {
        // comments first: the reactions of their comments go with them
        foreach ([new CommentDao(), new ReactionDao(), new WatchDao()] as $dao) {
            $dao->cleanUpDeletedSitesAndUsers();
        }
    }

    public function uninstall()
    {
        foreach ($this->daos() as $dao) {
            $dao->uninstall();
        }
    }

    /**
     * @param string[] $allTablesInstalled
     */
    public function getTablesInstalled(&$allTablesInstalled): void
    {
        foreach ([CommentDao::TABLE, ReactionDao::TABLE, WatchDao::TABLE] as $table) {
            $allTablesInstalled[] = Common::prefixTable($table);
        }
    }

    /**
     * A deleted website takes its conversations with it: comments, reactions and watches.
     */
    public function onSiteDeleted($idSite): void
    {
        $idSite = (int) $idSite;
        // reactions first: they are found through their comments
        StaticContainer::get(ReactionDao::class)->deleteSite($idSite);
        StaticContainer::get(WatchDao::class)->deleteSite($idSite);
        StaticContainer::get(CommentDao::class)->deleteSite($idSite);
    }

    /**
     * A deleted user's reactions and watches go. Their comments stay, shown as written by "Deleted user": the login
     * is removed from them, so a user created later with the same login does not become their author.
     */
    public function onUserDeleted($login): void
    {
        $login = (string) $login;
        if ($login === '') {
            return;
        }
        StaticContainer::get(ReactionDao::class)->deleteUser($login);
        StaticContainer::get(WatchDao::class)->deleteUser($login);
        StaticContainer::get(CommentDao::class)->anonymiseAuthor($login);
    }

    /**
     * @param string[] $stylesheets
     */
    public function getStylesheetFiles(&$stylesheets): void
    {
        $stylesheets[] = 'plugins/Comments/vue/src/CommentThread/CommentThread.less';
        $stylesheets[] = 'plugins/Comments/vue/src/CommentItem/CommentItem.less';
        $stylesheets[] = 'plugins/Comments/vue/src/CommentComposer/CommentComposer.less';
        $stylesheets[] = 'plugins/Comments/vue/src/CommentEmbed/CommentEmbed.less';
        $stylesheets[] = 'plugins/Comments/vue/src/ReportPicker/ReportPicker.less';
        $stylesheets[] = 'plugins/Comments/vue/src/EmbedPeriodSelector/EmbedPeriodSelector.less';
        $stylesheets[] = 'plugins/Comments/stylesheets/unwatch.less';
    }

    /**
     * @param string[] $translationKeys
     */
    public function getClientSideTranslationKeys(&$translationKeys): void
    {
        foreach (ClientTranslations::KEYS as $key) {
            $translationKeys[] = $key;
        }
    }

    /**
     * @return array<int, CommentDao|ReactionDao|WatchDao>
     */
    private function daos(): array
    {
        return [new CommentDao(), new ReactionDao(), new WatchDao()];
    }
}
