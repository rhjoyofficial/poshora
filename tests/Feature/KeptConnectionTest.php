<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\PlanCase;

/** The website keeps its connections open between pages. Nothing of the page before may be left in one. */
final class KeptConnectionTest extends PlanCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.kept' => [...(array) config('database.connections.pgsql'), 'options' => [PDO::ATTR_PERSISTENT => true]]]);
    }

    /** What the next page gets. */
    private function next(): Connection
    {
        DB::purge('kept');

        return DB::connection('kept');
    }

    private function one(Connection $at, string $question): mixed
    {
        return ((array) $at->selectOne("select $question as x"))['x'];
    }

    public function test_the_next_page_gets_the_same_connection_and_it_knows_nothing(): void
    {
        $page = $this->next();
        $number = $this->one($page, 'pg_backend_pid()');
        $page->select("select set_config('app.shop_id', ?, false), set_config('app.user_id', ?, false)", [(string) $this->shop->id, (string) $this->owner->id]);
        $this->assertSame($this->shop->id, $this->one($page, 'current_shop()'));
        $page->statement('set statement_timeout = 1234');
        $page->select('select pg_advisory_lock(4711)');

        $next = $this->next();
        $this->assertSame($number, $this->one($next, 'pg_backend_pid()'), 'it is the same one, or this shows nothing');
        $this->assertNull($this->one($next, 'current_shop()'));
        $this->assertNull($this->one($next, 'current_person()'));
        $this->assertSame(0, $this->one($next, '(select count(*) from orders) + (select count(*) from products) + (select count(*) from shop_members)'));
        $this->assertNotSame('1234ms', $this->one($next, "current_setting('statement_timeout')"));
        $this->assertSame(0, $this->one($next, "(select count(*) from pg_locks where locktype = 'advisory' and pid = pg_backend_pid())"));
    }

    public function test_a_page_that_died_in_the_middle_leaves_nothing_half_done(): void
    {
        $page = $this->next();
        $number = $this->one($page, 'pg_backend_pid()');
        $page->beginTransaction();
        $page->select("select set_config('app.shop_id', ?, true)", [(string) $this->shop->id]);
        $page->select('select pg_advisory_xact_lock(4712)');

        $next = $this->next();
        $this->assertSame($number, $this->one($next, 'pg_backend_pid()'));
        $this->assertFalse($next->getPdo()->inTransaction());
        $this->assertNull($this->one($next, 'current_shop()'));
        $this->assertSame(0, $this->one($next, "(select count(*) from pg_locks where locktype = 'advisory' and pid = pg_backend_pid())"));
    }

    public function test_a_page_that_died_after_a_refused_question_does_not_spoil_the_next(): void
    {
        $page = $this->next();
        $page->beginTransaction();
        try {
            $page->select('select 1 / 0');
            $this->fail('that can not be');
        } catch (QueryException) {
        }

        $this->assertSame(1, $this->one($this->next(), '1'));
    }
}
