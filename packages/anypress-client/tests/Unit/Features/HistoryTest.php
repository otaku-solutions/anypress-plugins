<?php

namespace Tests\Unit\Features;

use AnyPressClient\Features\History;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\TestCase;

class HistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('__')->returnArg();
        Functions\when('_n')->alias(fn ($one, $many, $n) => $n === 1 ? $one : $many);
    }

    /** @return array<string, array{string, string, ?string}> */
    public static function columns(): array
    {
        return [
            'text' => ['longtext', 'longtext', "('')"],
            'varchar' => ['varchar', 'varchar(100)', "''"],
            'number' => ['bigint', 'bigint unsigned', '0'],
            'decimal' => ['decimal', 'decimal(10,2)', '0'],
            'enum takes its first value' => ['enum', "enum('draft','paid')", "'draft'"],
            'dates are left alone' => ['datetime', 'datetime', null],
            'json is left alone' => ['json', 'json', null],
        ];
    }

    #[DataProvider('columns')]
    public function testMariadbDefaults(string $data, string $type, ?string $default): void
    {
        $this->assertSame($default, History::mariadb_default($data, $type));
    }

    public function testMessageNamesTheFirstChangeAndCountsTheRest(): void
    {
        $this->assertSame('Edited the page “About”', History::message(['Edited the page “About”']));
        $this->assertSame('Edited the page “About”, and 2 more changes', History::message(['Edited the page “About”', 'Edited the menu “Main”', 'Turned on the plugin x']));
    }

    public function testHourlySavesAndTheStartingPointAreNotOfferedForUndo(): void
    {
        $this->assertTrue(History::undoable('Edited the page “About”'));
        $this->assertTrue(History::undoable('Revert "Edited the page “About”"'));
        $this->assertFalse(History::undoable('Hourly save'));
        $this->assertFalse(History::undoable('Store moved to History'));
        $this->assertFalse(History::undoable('Initialize data repository'));
    }

    public function testOffUnlessTheStoreTurnedItOn(): void
    {
        $this->assertFalse(History::is_on());
    }

    public function testSavePointCommitsOnlyTheContentTablesWithWhoMadeTheChange(): void
    {
        if (!defined('ANYPRESS_CLIENT_VERSION')) {
            define('ANYPRESS_CLIENT_VERSION', 'test');
        }
        Functions\when('get_option')->justReturn(ANYPRESS_CLIENT_VERSION);
        $user = new class {
            public string $display_name = 'Jo Smith';
            public string $user_login = 'jo';
            public string $user_email = 'jo@anypress.example';
            public function exists(): bool { return true; }
        };
        Functions\when('wp_get_current_user')->justReturn($user);
        $db = new class {
            public string $prefix = 'wp_';
            /** @var string[] */
            public array $queries = [];
            public function suppress_errors(bool $on): bool { return false; }
            public function prepare(string $sql, ...$args): string { return vsprintf(str_replace('%s', "'%s'", $sql), $args); }
            public function query(string $sql) { $this->queries[] = $sql; return 1; }
        };
        $history = new History($db);
        $history->note('Edited the page “About”');
        $history->save_point();
        $this->assertStringStartsWith("CALL DOLT_ADD('wp_posts', 'wp_postmeta'", $db->queries[0]);
        $this->assertStringNotContainsString('order', $db->queries[0]);
        $this->assertSame("CALL DOLT_COMMIT('-m', 'Edited the page “About”', '--author', 'Jo Smith <jo@anypress.example>', '--skip-empty')", $db->queries[1]);
        $this->assertSame([], $history->changes());
    }

    /** A database whose save point "Edited the product “Mug”" changed this many product rows. */
    private function productDb(?int $rows): object
    {
        return new class ($rows) {
            public string $prefix = 'wp_';
            public string $last_error = '';
            /** @var string[] */
            public array $queries = [];
            public function __construct(private ?int $rows) {}
            public function suppress_errors(bool $on): bool { return false; }
            public function prepare(string $sql, ...$args): string { return vsprintf(str_replace('%s', "'%s'", $sql), $args); }
            public function query(string $sql) { $this->queries[] = $sql; return 1; }
            public function get_var(string $sql)
            {
                if (str_contains($sql, 'FROM dolt_log')) {
                    return 'Edited the product “Mug”';
                }
                return $this->rows === null ? null : (string) $this->rows;
            }
        };
    }

    public function testAnUndoOfAChangeToAShopProductIsRefusedAndChangesNothing(): void
    {
        $db = $this->productDb(1);
        $problem = (new History($db))->undo(str_repeat('a', 32));
        $this->assertStringContainsString('shop product', (string) $problem);
        $this->assertSame([], $db->queries);
    }

    public function testAnUndoIsRefusedWhenDoltCantSayWhetherAProductChanged(): void
    {
        $db = $this->productDb(null);
        $this->assertStringContainsString('shop product', (string) (new History($db))->undo(str_repeat('a', 32)));
        $this->assertSame([], $db->queries);
    }

    public function testAnUndoOfAChangeWithoutProductsGoesAhead(): void
    {
        Functions\when('wp_get_current_user')->justReturn(null);
        Functions\when('get_bloginfo')->justReturn('Shop');
        Functions\when('get_option')->justReturn('owner@anypress.example');
        Functions\when('wp_cache_flush')->justReturn(true);
        $db = $this->productDb(0);
        $this->assertNull((new History($db))->undo(str_repeat('a', 32)));
        $this->assertStringStartsWith("CALL DOLT_REVERT('--author', 'Shop <owner@anypress.example>', '" . str_repeat('a', 32) . "')", $db->queries[1]);
    }
}
