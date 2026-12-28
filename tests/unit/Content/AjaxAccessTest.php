<?php

/**
 * Who may call the translations manager's AJAX actions, at either host.
 *
 * The translation-management actions once checked only Joomla's CSRF token.
 * Joomla hands that token to every visitor on every page that loads its core
 * script, so the check let anyone call them from the site. These tests pin the
 * gate in front of every action but the tooltip's:
 * - the request must come from the administrator application;
 * - the user must be allowed to open and edit plugins.
 *
 * The actions live in the library's TranslationsManagerActions now. The
 * scripture package's system plugin hosts them, and this content plugin still
 * forwards them for pages that post here, so every case runs at both hosts.
 * getPassage, the scripture tooltip's read-only endpoint, stays public and
 * stays with the content plugin.
 *
 * The tests drive the real hosts with a stubbed application. Session's stub
 * answers checkToken() with Session::$tokenValid, so a test can model a
 * request that carries the page's token, as an attacker's would.
 *
 * @package    CWM.Plugin.Content.Cwmscripture.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 *
 * @since  1.2.20
 */

namespace CWM\Plugin\Content\Cwmscripture\Tests\Content;

use CWM\Library\Scripture\Ajax\TranslationsManagerActions;
use CWM\Plugin\Content\Cwmscripture\Extension\Cwmscripture as ContentPlugin;
use CWM\Plugin\System\Cwmscripture\Extension\Cwmscripture;
use Joomla\CMS\Session\Session;
use Joomla\Event\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * @since 1.2.20
 */
final class AjaxAccessTest extends TestCase
{
    /**
     * The two rights the gate asks for.
     *
     * @var    list<string>
     * @since  1.2.20
     */
    private const PLUGIN_EDITOR = ['core.manage com_plugins', 'core.edit com_plugins'];

    /**
     * Reset the token stub.
     *
     * @return  void
     *
     * @since   1.2.20
     */
    protected function tearDown(): void
    {
        Session::$tokenValid = false;
    }

    /**
     * Every management action, at each host.
     *
     * @return  array<string, array{0: string, 1: string}>  Host and action
     *
     * @since   1.2.20
     */
    public static function managementActions(): array
    {
        $cases = [];

        foreach (['system'] as $host) {
            foreach ([...TranslationsManagerActions::RESULT_ACTIONS, ...array_keys(TranslationsManagerActions::JSON_ACTIONS)] as $action) {
                $cases["$host: $action"] = [$host, $action];
            }
        }

        return $cases;
    }

    /**
     * A site visitor holding the page's token is refused.
     *
     * @param   string  $host    content or system
     * @param   string  $action  The action requested
     *
     * @return  void
     *
     * @since   1.2.20
     */
    #[DataProvider('managementActions')]
    #[TestDox('A site visitor holding the token is refused ($_dataName)')]
    public function testSiteVisitorWithTheTokenIsRefused(string $host, string $action): void
    {
        // Every frontend page hands its visitor the session's token, so this
        // models anyone at all. Without the gate, the action would run.
        Session::$tokenValid = true;

        self::assertRefused($action, self::dispatch($host, $action, 'site', self::user(guest: true)));
    }

    /**
     * A site user is refused, even one who may edit plugins.
     *
     * @param   string  $host    content or system
     * @param   string  $action  The action requested
     *
     * @return  void
     *
     * @since   1.2.20
     */
    #[DataProvider('managementActions')]
    #[TestDox('A logged-in site user is refused, even one who may edit plugins ($_dataName)')]
    public function testSiteUserIsRefusedWhateverTheirRights(string $host, string $action): void
    {
        Session::$tokenValid = true;

        self::assertRefused($action, self::dispatch($host, $action, 'site', self::user(self::PLUGIN_EDITOR)));
    }

    /**
     * An API request is refused. A system plugin loads in the API too.
     *
     * @param   string  $host    content or system
     * @param   string  $action  The action requested
     *
     * @return  void
     *
     * @since   1.2.29
     */
    #[DataProvider('managementActions')]
    #[TestDox('An API request is refused, even from a user who may edit plugins ($_dataName)')]
    public function testApiRequestIsRefused(string $host, string $action): void
    {
        Session::$tokenValid = true;

        self::assertRefused($action, self::dispatch($host, $action, 'api', self::user(self::PLUGIN_EDITOR)));
    }

    /**
     * An administrator with no rights over plugins is refused.
     *
     * @param   string  $host    content or system
     * @param   string  $action  The action requested
     *
     * @return  void
     *
     * @since   1.2.20
     */
    #[DataProvider('managementActions')]
    #[TestDox('An administrator with no rights over plugins is refused ($_dataName)')]
    public function testAdministratorWithoutPluginRightsIsRefused(string $host, string $action): void
    {
        Session::$tokenValid = true;

        self::assertRefused($action, self::dispatch($host, $action, 'administrator', self::user()));
    }

    /**
     * Rights that open only half the gate, at each host.
     *
     * @return  array<string, array{0: string, 1: list<string>}>  Host and rights
     *
     * @since   1.2.20
     */
    public static function partialRights(): array
    {
        $cases = [];

        foreach (['system'] as $host) {
            // Joomla's default Manager group: core.edit is granted site-wide,
            // core.manage only to Administrators, so Managers can't open the
            // plugin manager. core.edit alone must not be enough.
            $cases["$host: edit only, as a default Manager"] = [$host, ['core.edit com_plugins']];
            $cases["$host: manage only"]                     = [$host, ['core.manage com_plugins']];
        }

        return $cases;
    }

    /**
     * An administrator who cannot both open and edit plugins is refused.
     *
     * @param   string        $host    content or system
     * @param   list<string>  $grants  The rights the user holds
     *
     * @return  void
     *
     * @since   1.2.20
     */
    #[DataProvider('partialRights')]
    #[TestDox('⚠️ An administrator who cannot both open and edit plugins is refused ($_dataName)')]
    public function testPartialPluginRightsAreRefused(string $host, array $grants): void
    {
        Session::$tokenValid = true;

        self::assertRefused('removeAllTranslations', self::dispatch($host, 'removeAllTranslations', 'administrator', self::user($grants)));
    }

    /**
     * An administrator who may edit plugins gets through, and the action's own
     * token check still runs.
     *
     * @param   string  $host    content or system
     * @param   string  $action  The action requested
     *
     * @return  void
     *
     * @since   1.2.20
     */
    #[DataProvider('managementActions')]
    #[TestDox('An administrator who may edit plugins gets through, and the token is still checked ($_dataName)')]
    public function testAdministratorWhoMayEditPluginsReachesTheAction(string $host, string $action): void
    {
        // The token is invalid, so the action stops at its own token check.
        // Reaching that check shows the gate let the user through.
        Session::$tokenValid = false;
        $user                = self::user(self::PLUGIN_EDITOR);

        $reply = self::dispatch($host, $action, 'administrator', $user);

        self::assertContains($reply['message'], ['JINVALID_TOKEN', 'Invalid token'], $action . ' must reach its token check: ' . json_encode($reply));
        self::assertSame([['core.manage', 'com_plugins'], ['core.edit', 'com_plugins']], $user->asked, 'The gate asks for both rights on com_plugins');
    }

    /**
     * The tooltip's endpoint stays public, at the content plugin.
     *
     * @return  void
     *
     * @since   1.2.20
     */
    #[TestDox('⚠️ The scripture tooltip stays public: a site visitor reaches getPassage')]
    public function testTooltipStaysPublic(): void
    {
        $reply = self::dispatch('content', 'getPassage', 'site', self::user(guest: true));

        self::assertSame('json', $reply['kind']);
        self::assertSame('Not a scripture reference', $reply['message'], 'The tooltip endpoint must have run');
    }

    /**
     * The system plugin leaves the tooltip to the content plugin: com_ajax
     * sends both the same event, so it must answer nothing for getPassage.
     *
     * @return  void
     *
     * @since   1.2.29
     */
    #[TestDox('The system plugin answers nothing for getPassage')]
    public function testSystemPluginDoesNotServeTheTooltip(): void
    {
        Session::$tokenValid = true;

        self::assertSame(['kind' => 'silent', 'output' => ''], self::dispatch('system', 'getPassage', 'administrator', self::user(self::PLUGIN_EDITOR), true));
        self::assertSame(['kind' => 'silent', 'output' => ''], self::dispatch('system', 'getPassage', 'site', self::user(guest: true), true));
    }

    /**
     * The content plugin leaves the translations manager to the system
     * plugin, which hears the same event.
     *
     * @param   string  $host    Unused; the provider's host column
     * @param   string  $action  The action
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    #[DataProvider('managementActions')]
    #[TestDox('The content plugin answers nothing for $action')]
    public function testContentPluginLeavesManagementActionsAlone(string $host, string $action): void
    {
        Session::$tokenValid = true;

        self::assertSame(['kind' => 'silent', 'output' => ''], self::dispatch('content', $action, 'administrator', self::user(self::PLUGIN_EDITOR), true));
    }

    /**
     * The system plugin subscribes to com_ajax's event for its name.
     *
     * @return  void
     *
     * @since   1.2.29
     */
    #[TestDox('The system plugin subscribes to onAjaxCwmscripture, which the library\'s field checks for')]
    public function testSystemPluginSubscribesToItsAjaxEvent(): void
    {
        self::assertSame('onAjaxCwmscripture', Cwmscripture::getSubscribedEvents()['onAjaxCwmscripture'] ?? null);
        self::assertTrue(method_exists(Cwmscripture::class, 'onAjaxCwmscripture'));
    }

    /**
     * The action list covers both kinds of action.
     *
     * @return  void
     *
     * @since   1.2.20
     */
    #[TestDox('The action list covers both kinds of action, at the system plugin')]
    public function testActionListIsNotVacuous(): void
    {
        $actions = array_unique(array_column(self::managementActions(), 1));

        self::assertGreaterThanOrEqual(12, \count($actions));
        self::assertNotContains('getPassage', $actions);

        foreach (['removeAllTranslations', 'downloadTranslation', 'syncApiBible', 'saveParams', 'download', 'remove'] as $action) {
            self::assertContains($action, $actions);
        }

        self::assertSame(['system'], array_values(array_unique(array_column(self::managementActions(), 0))));
    }

    /**
     * Assert the action was refused before it ran.
     *
     * @param   string                                            $action  The action requested
     * @param   array{kind: string, message: string, code: int}  $reply   How the host answered
     *
     * @return  void
     *
     * @since   1.2.20
     */
    private static function assertRefused(string $action, array $reply): void
    {
        self::assertSame(
            'JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN',
            $reply['message'],
            $action . ' must be refused before it runs, but answered: ' . json_encode($reply)
        );

        if ($reply['kind'] === 'exception') {
            self::assertSame(403, $reply['code']);
        }
    }

    /**
     * A user with the given rights.
     *
     * @param   list<string>  $grants  "action asset" pairs the user holds
     * @param   bool          $guest   Whether the user is a guest
     *
     * @return  object  The user
     *
     * @since   1.2.20
     */
    private static function user(array $grants = [], bool $guest = false): object
    {
        return new class ($grants, $guest) {
            /** @var list<array{0: string, 1: ?string}> */
            public array $asked = [];

            public function __construct(private readonly array $grants, public readonly bool $guest)
            {
            }

            public function authorise(string $action, ?string $asset = null): bool
            {
                $this->asked[] = [$action, $asset];

                return \in_array($action . ' ' . $asset, $this->grants, true);
            }
        };
    }

    /**
     * Send one action to a host and report how it answered.
     *
     * @param   string       $host           content or system
     * @param   string       $action         The action requested
     * @param   string       $client         The application the request comes from
     * @param   object|null  $user           The user
     * @param   bool         $mayStaySilent  Whether answering nothing is an outcome, not a failure
     *
     * @return  array<string, mixed>  How the host answered
     *
     * @since   1.2.20
     */
    private static function dispatch(string $host, string $action, string $client, ?object $user, bool $mayStaySilent = false): array
    {
        $closed = new class ('closed') extends \RuntimeException {};
        $app    = new class ($action, $client, $user, $closed) {
            public function __construct(
                private readonly string $action,
                private readonly string $client,
                private readonly ?object $user,
                private readonly \RuntimeException $closed
            ) {
            }

            public function isClient(string $name): bool
            {
                return $name === $this->client;
            }

            public function getIdentity(): ?object
            {
                return $this->user;
            }

            public function getInput(): object
            {
                return new class ($this->action) {
                    public function __construct(private readonly string $action)
                    {
                    }

                    public function getCmd(string $name, string $default = ''): string
                    {
                        return $name === 'action' ? $this->action : ($name === 'abbreviation' ? 'kjv' : $default);
                    }

                    public function getString(string $name, string $default = ''): string
                    {
                        return $default;
                    }
                };
            }

            public function close($code = 0): void
            {
                throw $this->closed;
            }
        };

        if ($host === 'content') {
            $plugin = new ContentPlugin(null, ['params' => ['default_version' => 'kjv', 'gdpr_mode' => 1]]);
            $method = 'onAjaxCwmscripture';
        } else {
            $plugin = (new \ReflectionClass(Cwmscripture::class))->newInstanceWithoutConstructor();
            $method = 'onAjaxCwmscripture';
        }

        $plugin->setApplication($app);
        $thrown = null;
        ob_start();

        try {
            $plugin->{$method}(new Event($method));
        } catch (\RuntimeException $e) {
            $thrown = $e;
        } finally {
            $output = (string) ob_get_clean();
        }

        if ($thrown === null && $mayStaySilent) {
            return ['kind' => 'silent', 'output' => $output];
        }

        self::assertNotNull($thrown, $action . ' returned without answering: the request must be closed, or refused');

        if ($thrown !== $closed) {
            return ['kind' => 'exception', 'message' => $thrown->getMessage(), 'code' => (int) $thrown->getCode()];
        }

        $reply = json_decode($output, true);
        self::assertIsArray($reply, $action . ' must answer with JSON: ' . $output);

        return ['kind' => 'json', 'message' => (string) ($reply['message'] ?? ''), 'code' => 200];
    }
}
