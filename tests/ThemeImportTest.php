<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Facades\XeMenu;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Xpressengine\Config\ConfigEntity;
use Xpressengine\Config\ConfigManager;
use Xpressengine\Menu\MenuHandler;
use Xpressengine\Menu\Models\Menu;
use Xpressengine\Menu\Models\MenuItem;
use Xpressengine\Plugins\DemoImport\Exceptions\ExistThemeNameException;
use Xpressengine\Plugins\DemoImport\Handler;
use Xpressengine\Theme\Constructs\AbstractTheme;
use Xpressengine\Theme\Stores\ThemeInstanceHierarchyStore;
use Xpressengine\Theme\Stores\ThemeInstanceStore;
use Xpressengine\Theme\ThemeEntity;
use Xpressengine\Theme\ThemeHandler;

require_once __DIR__.'/../src/Exceptions/ExistThemeNameException.php';
require_once __DIR__.'/../src/Handler.php';

final class ThemeImportTest extends TestCase
{
    public static function existingInstances(): array
    {
        return ['fresh theme' => [false, 0], 'instances 9 and 10' => [true, 11]];
    }

    #[DataProvider('existingInstances')]
    public function testRepeatedTogetherStyleImportKeepsLayoutsAndWidgetReferencesSeparate(bool $existing, int $first): void
    {
        if (!class_exists('XeMenu', false)) {
            class_alias(XeMenu::class, 'XeMenu');
        }
        if (!class_exists('Auth', false)) {
            class_alias(Auth::class, 'Auth');
        }

        $theme = $this->demoTheme();
        $prefix = 'theme.settings.'.$theme->getId();
        $configs = $existing ? [
            $prefix.'.10' => new ConfigEntity(['name' => $prefix.'.10', 'vars' => '{"layoutType":"existing"}']),
            $prefix.'.9' => new ConfigEntity(['name' => $prefix.'.9', 'vars' => '{"layoutType":"older"}']),
        ] : [];
        $store = $this->createStub(ConfigManager::class);
        $store->method('get')->willReturnCallback(static function (string $name) use (&$configs, $prefix): ?ConfigEntity {
            return $name === $prefix ? new ConfigEntity(['name' => $name]) : ($configs[$name] ?? null);
        });
        $save = static function (string $name, array $vars) use (&$configs): ConfigEntity {
            return $configs[$name] = new ConfigEntity(['name' => $name, 'vars' => json_encode($vars, JSON_THROW_ON_ERROR)]);
        };
        $store->method('set')->willReturnCallback($save);
        $store->method('add')->willReturnCallback($save);
        $store->method('children')->willReturnCallback(static function (ConfigEntity $parent) use (&$configs): array {
            return array_filter($configs, static fn (ConfigEntity $config) => str_starts_with($config->name, $parent->name.'.'));
        });

        $instances = new ThemeInstanceStore($store, new ThemeInstanceHierarchyStore($store));
        $themes = $this->createStub(ThemeHandler::class);
        $themes->method('getAllTheme')->willReturn(['unavailable' => null, $theme->getId() => $theme]);
        $themes->method('setThemeInstancePayload')->willReturnCallback($instances->persistThemeInstance(...));

        $menus = new class($store) extends MenuHandler {
            public function __construct(ConfigManager $configs)
            {
                $this->configs = $configs;
            }

            public function createItem(Menu $menu, array $attributes, array $menuTypeInput = []): MenuItem
            {
                return (new MenuItem)->forceFill(['id' => $menu->id.'-'.$attributes['type']]);
            }

            public function permKeyString(MenuItem $item): string
            {
                return $item->id;
            }
        };

        $permissions = new class {
            public function register($key, $grant): void {}
        };
        $widgets = new class {
            public array $contents = [];

            public function update(string $id, array $contents): void
            {
                $this->contents[$id] = $contents['content'];
            }
        };
        $board = new class {
            public array $articles = [];

            public function add(array $article, $user, $config): void
            {
                $this->articles[$article['instance_id']] = $article['title'];
            }
        };
        $handler = new class extends Handler {
            private int $menuNumber = 0;

            protected function createMenu($theme): Menu
            {
                return (new Menu)->forceFill(['id' => 'menu'.++$this->menuNumber]);
            }

            public function getUrl($prefix): string
            {
                return 'demo';
            }
        };

        $previous = Application::getInstance();
        $previousFacade = Facade::getFacadeApplication();
        $app = new Application;
        $app->instance(ThemeHandler::class, $themes);
        $app->instance(ThemeInstanceStore::class, $instances);
        $app->instance(MenuHandler::class, $menus);
        $app->alias(MenuHandler::class, 'xe.menu');
        $app->instance('xe.permission', $permissions);
        $app->instance('xe.widgetbox', $widgets);
        $app->instance('xe.board.handler', $board);
        $app->instance('xe.board.config', $store);
        $app->instance('auth', $this->createStub(Guard::class));
        Facade::clearResolvedInstance(MenuHandler::class);
        Facade::clearResolvedInstance('auth');
        Facade::setFacadeApplication($app);

        try {
            $handler->storeDemoData($theme->getId());
            $handler->storeDemoData($theme->getId());

            if ($existing) {
                self::assertSame('existing', $configs[$prefix.'.10']->get('layoutType'));
                self::assertSame('older', $configs[$prefix.'.9']->get('layoutType'));
            }
            foreach ([1 => $first, 2 => $first + 2] as $number => $main) {
                $menuId = 'menu'.$number;
                $mainId = $theme->getId().'.'.$main;
                $subId = $theme->getId().'.'.($main + 1);
                $menuTheme = $menus->getMenuTheme((new Menu)->forceFill(['id' => $menuId]));
                $homeTheme = $menus->getMenuItemTheme((new MenuItem)->forceFill(['id' => $menuId.'-home']));
                foreach (['desktopTheme', 'mobileTheme'] as $device) {
                    self::assertSame($subId, $menuTheme->get($device));
                    self::assertSame($mainId, $homeTheme->get($device));
                }
                self::assertSame($mainId, $instances->loadThemeInstance($mainId)->get('_configId'));
                self::assertSame('main', $instances->loadThemeInstance($mainId)->get('layoutType'));
                self::assertSame('sub', $instances->loadThemeInstance($subId)->get('layoutType'));
                self::assertSame([['board_id' => $menuId.'-board']], $widgets->contents['widgetpage-'.$menuId.'-home']);
                self::assertSame('Welcome', $board->articles[$menuId.'-board']);
            }
        } finally {
            Application::setInstance($previous);
            Facade::clearResolvedInstance(MenuHandler::class);
            Facade::clearResolvedInstance('auth');
            Facade::setFacadeApplication($previousFacade);
        }
    }

    public function testUnavailableThemeIsRejectedBeforeCreatingAMenu(): void
    {
        $theme = new ThemeEntity(new class extends AbstractTheme {
            public static function getId() { return 'theme/unsupported@demo'; }
            public function render() { return ''; }
            public function getThemeConfigInformation() { return []; }
        });

        $this->expectException(NotFoundHttpException::class);
        $this->importFrom([$theme, null], $theme->getId());
    }

    public function testDuplicateDemoThemeIdIsRejected(): void
    {
        $theme = $this->demoTheme();

        $this->expectException(ExistThemeNameException::class);
        $this->importFrom([$theme, $theme], $theme->getId());
    }

    private function importFrom(array $themes, string $id): void
    {
        $handler = $this->createStub(ThemeHandler::class);
        $handler->method('getAllTheme')->willReturn($themes);
        $previous = Application::getInstance();
        $app = new Application;
        $app->instance(ThemeHandler::class, $handler);

        try {
            (new Handler)->storeDemoData($id);
        } finally {
            Application::setInstance($previous);
        }
    }

    private function demoTheme(): ThemeEntity
    {
        return new ThemeEntity(new class extends AbstractTheme {
            public static function getId() { return 'theme/together@demo'; }
            public static function getTitle() { return 'Together'; }
            public function render() { return ''; }

            public function getThemeConfigInformation(): array
            {
                return [
                    'Together::MAIN_THEME_CONFIG' => ['_configId' => 'old', 'layoutType' => 'main'],
                    'Together::SUB_THEME_CONFIG' => ['layoutType' => 'sub'],
                ];
            }

            public function getMenuItemContents(): array
            {
                return [
                    'widgetpage' => ['Together::WIDGETPAGE' => [
                        'input' => ['type' => 'home'],
                        'menuType' => [],
                        'options' => ['theme' => 'Together::MAIN_THEME_CONFIG'],
                    ]],
                    'board' => ['Together::NOTICE_BOARD' => ['input' => ['type' => 'board'], 'menuType' => []]],
                ];
            }

            public function getBoardContentsInformation(): array
            {
                return ['Together::NOTICE_BOARD' => [['title' => 'Welcome']]];
            }

            public function getWidgetpageContentsInformation(): array
            {
                return ['Together::WIDGETPAGE' => [['board_id' => 'Together::NOTICE_BOARD']]];
            }
        });
    }
}
