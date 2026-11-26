<?php

namespace Tests\Feature\Lecturer;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Subject;
use App\Models\User;
use App\Support\AnnouncementReach;
use Closure;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * GROUPS is a reserved word in MySQL 8, so the groups table must always be quoted. MariaDB and SQLite accept it bare,
 * so running a query proves nothing: these tests read the SQL as the MySQL grammar writes it.
 */
class ReservedWordQueryTest extends TestCase
{
    use RefreshDatabase;

    /** The word "groups" used as a name without backticks. group_members and groups_count are other words. */
    private const BARE_GROUPS = '/(?<![`\w])groups(?![`\w])/i';

    protected User $lecturer;

    protected Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lecturer = User::factory()->lecturer()->create(['must_change_password' => false]);
        $this->subject = Subject::create(['lecturer_id' => $this->lecturer->id, 'code' => 'SECJ3104', 'name' => 'App Dev', 'group_size' => 4]);

        // Two groups. One student sits in both (counted once), one account is switched off.
        $first = Group::create(['subject_id' => $this->subject->id, 'name' => 'G1', 'group_size' => 4]);
        $second = Group::create(['subject_id' => $this->subject->id, 'name' => 'G2', 'group_size' => 4]);
        $both = User::factory()->student()->create();
        $inactive = User::factory()->student()->create(['is_active' => false]);

        foreach ([[$first, $both], [$second, $both], [$second, $inactive]] as [$group, $student]) {
            GroupMember::create(['group_id' => $group->id, 'user_id' => $student->id, 'joined_at' => now()]);
        }
    }

    /**
     * Every statement the callback runs, written with the MySQL grammar. SQLite also reads backticks, so they still run.
     *
     * @return Collection<int, string>
     */
    protected function mysqlQueries(Closure $run): Collection
    {
        $connection = DB::connection();
        $original = $connection->getQueryGrammar();
        $connection->setQueryGrammar(new MySqlGrammar($connection));
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $run();

            return collect($connection->getQueryLog())->pluck('query');
        } finally {
            $connection->disableQueryLog();
            $connection->setQueryGrammar($original);
        }
    }

    public function test_the_dashboard_student_count_quotes_the_groups_table(): void
    {
        // Read from the view as it renders: the response itself is rewritten by middleware and keeps no view data.
        $cards = null;
        View::composer('lecturer.dashboard', function ($view) use (&$cards) {
            $cards = $view->getData()['cards'];
        });

        $queries = $this->mysqlQueries(function () {
            $this->actingAs($this->lecturer)->get(route('lecturer.dashboard'))->assertOk();
        });

        // The dashboard's own count joins no users table; the announcement audience does.
        $count = $queries->filter(fn ($sql) => str_contains($sql, 'count(distinct group_members.user_id)') && ! str_contains($sql, '`users`'));

        $this->assertCount(1, $count);
        $this->assertStringContainsString('select `groups`.`subject_id` as `subject_id`, count(distinct group_members.user_id) as total', $count->first());

        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression(self::BARE_GROUPS, $sql);
        }

        // The figure is unchanged: two students, the one in both groups counted once.
        $this->assertSame(2, $cards->first()['students']);
    }

    public function test_the_announcement_audience_quotes_the_groups_table(): void
    {
        $audience = null;

        $queries = $this->mysqlQueries(function () use (&$audience) {
            $audience = app(AnnouncementReach::class)->audience([$this->subject->id]);
        });

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('select `groups`.`subject_id` as `subject_id`, count(distinct group_members.user_id) as total', $queries->first());
        $this->assertDoesNotMatchRegularExpression(self::BARE_GROUPS, $queries->first());
        $this->assertSame([$this->subject->id => 1], $audience->map(fn ($total) => (int) $total)->all());
    }
}
