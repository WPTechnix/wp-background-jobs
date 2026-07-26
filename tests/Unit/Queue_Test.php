<?php

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Tests\Unit;

use InvalidArgumentException;
use Mockery;
use RuntimeException;
use stdClass;
use WPTechnix\WP_Background_Jobs\Queue;
use WPTechnix\WP_Background_Jobs\Support\Serializer;
use WPTechnix\WP_Background_Jobs\Tests\Support\Succeeding_Job;
use WPTechnix\WP_Background_Jobs\Tests\TestCase;

/**
 * @see Queue
 */
final class Queue_Test extends TestCase
{
	private const JOBS_TABLE = 'wp_test_jobs';

	private const FAILURES_TABLE = 'wp_test_job_failures';

	/**
	 * Every query the mocked wpdb was asked to run, in order.
	 *
	 * @var list<string>
	 */
	private array $queries = [];

	/**
	 * Creates a Queue with a mocked wpdb.
	 *
	 * The baseline expectations are registered with `byDefault()` on purpose.
	 * Mockery matches expectations in declaration order and always considers a
	 * `zeroOrMoreTimes()` one eligible, so a plain baseline would shadow every
	 * per-test expectation added by `$customize` — the returns would be ignored
	 * and the counts would never be met. `byDefault()` moves the baseline into
	 * the fallback set, which is only consulted when nothing else matches.
	 *
	 * @param callable|null $customize Receives the Mockery mock to add / override expectations.
	 */
	private function make_queue(?callable $customize = null, int $reserve_timeout = 300): Queue
	{
		$wpdb = Mockery::mock('wpdb');
		$wpdb->prefix = 'wp_';
		$wpdb->insert_id = 0;

		$queries = &$this->queries;
		$wpdb->shouldReceive('prepare')->andReturnUsing(
			static function (string $query, ...$args) {
				return TestCase::prepare_sql($query, ...$args);
			}
		)->byDefault();

		$wpdb->shouldReceive('query')->andReturnUsing(
			static function (string $query) use (&$queries) {
				$queries[] = $query;

				return 1;
			}
		)->byDefault();

		$wpdb->shouldReceive('get_var')->andReturnUsing(
			static function (string $query) use (&$queries) {
				$queries[] = $query;

				return null;
			}
		)->byDefault();

		$wpdb->shouldReceive('get_row')->andReturn(null)->byDefault();
		$wpdb->shouldReceive('get_results')->andReturn([])->byDefault();
		$wpdb->shouldReceive('insert')->andReturn(1)->byDefault();
		$wpdb->shouldReceive('update')->andReturn(1)->byDefault();
		$wpdb->shouldReceive('delete')->andReturn(1)->byDefault();

		if (null !== $customize) {
			$customize($wpdb);
		}

		return new Queue(
			$wpdb,
			self::JOBS_TABLE,
			self::FAILURES_TABLE,
			new Serializer(true),
			$reserve_timeout
		);
	}

	/**
	 * Records queries reaching the mock so a test can assert on the generated SQL.
	 */
	private function recording(callable $return): callable
	{
		$queries = &$this->queries;

		return static function (string $query) use (&$queries, $return) {
			$queries[] = $query;

			return $return($query);
		};
	}

	/**
	 * Answers successive candidate lookups with the given ids, then with none.
	 *
	 * An exhausted Mockery expectation is still used as a fallback when no other
	 * one matches, so a `once()` bound to a fixed id would keep handing the same
	 * candidate back and spin pop() through its whole claim budget. Draining a
	 * list models the queue emptying out instead.
	 *
	 * @param string ...$ids The ids to return, in order.
	 */
	private function returns_candidates(string ...$ids): callable
	{
		$queries = &$this->queries;
		$remaining = $ids;

		return static function (string $query) use (&$queries, &$remaining) {
			$queries[] = $query;

			return array_shift($remaining);
		};
	}

	/** @return list<string> */
	private function queries_matching(string $needle): array
	{
		return array_values(
			array_filter($this->queries, static fn (string $query) => str_contains($query, $needle))
		);
	}

	private static function payload_row(int $id, int $attempts, string $queue = 'default'): stdClass
	{
		$row = new stdClass();
		$row->id = (string) $id;
		$row->queue = $queue;
		$row->payload = (new Serializer(true))->serialize(new Succeeding_Job(3));
		$row->attempts = (string) $attempts;

		return $row;
	}

	// ---- Constructor ----

	/** @return array<string, array{string, string}> */
	public static function invalid_table_provider(): array
	{
		return [
			'sql injection attempt' => ['wp_jobs; DROP TABLE users', self::FAILURES_TABLE],
			'backtick' => ['wp_`jobs`', self::FAILURES_TABLE],
			'space' => ['wp jobs', self::FAILURES_TABLE],
			'empty' => ['', self::FAILURES_TABLE],
			'invalid failures table' => [self::JOBS_TABLE, 'wp_fail-ures'],
		];
	}

	/** @dataProvider invalid_table_provider */
	public function test_constructor_rejects_invalid_tables(string $jobs, string $failures): void
	{
		$this->expectException(InvalidArgumentException::class);

		new Queue(Mockery::mock('wpdb'), $jobs, $failures, new Serializer(true));
	}

	/**
	 * A zero or negative reserve timeout would put the reclaim threshold at or
	 * after "now", freeing reservations held by workers still running them.
	 */
	public function test_constructor_clamps_non_positive_reserve_timeout(): void
	{
		$queue = $this->make_queue(null, 0);

		$queue->reclaim();

		$threshold = $this->captured_reclaim_threshold();
		$this->assertLessThanOrEqual(
			time() - 30,
			strtotime($threshold . ' UTC'),
			'Reclaim threshold must stay at least the minimum reserve window in the past'
		);
	}

	public function test_constructor_keeps_reserve_timeout_above_the_floor(): void
	{
		$queue = $this->make_queue(null, 600);

		$queue->reclaim();

		$threshold = $this->captured_reclaim_threshold();
		$this->assertEqualsWithDelta(
			time() - 600,
			strtotime($threshold . ' UTC'),
			5,
			'Reclaim threshold must honour a configured timeout above the floor'
		);
	}

	private function captured_reclaim_threshold(): string
	{
		$reclaims = $this->queries_matching('SET reserved_at = NULL');
		$this->assertNotEmpty($reclaims, 'reclaim() must issue an UPDATE');

		$matched = preg_match("/reserved_at <= '([^']+)'/", $reclaims[0], $matches);
		$this->assertSame(1, $matched, 'reclaim() must bind a threshold: ' . $reclaims[0]);

		return $matches[1];
	}

	// ---- push() ----

	public function test_push_success(): void
	{
		$captured = null;

		$queue = $this->make_queue(static function ($wpdb) use (&$captured) {
			$wpdb->insert_id = 42;
			$wpdb->shouldReceive('insert')->once()->andReturnUsing(
				static function (string $table, array $data, array $formats) use (&$captured) {
					$captured = [$table, $data, $formats];

					return 1;
				}
			);
		});

		$job = new Succeeding_Job(1);

		$this->assertSame(42, $queue->push($job));
		$this->assertSame(42, $job->get_id(), 'push() must stamp the job with its new id');

		[$table, $data, $formats] = $captured;
		$this->assertSame(self::JOBS_TABLE, $table);
		$this->assertSame('default', $data['queue']);
		$this->assertSame(0, $data['attempts']);
		$this->assertCount(count($data), $formats, 'Every column needs a format specifier');
		$this->assertInstanceOf(
			Succeeding_Job::class,
			(new Serializer(true))->unserialize($data['payload']),
			'The stored payload must round-trip back to the job'
		);
	}

	public function test_push_failure_returns_false_and_leaves_the_job_unstamped(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('insert')->once()->andReturn(false);
		});

		$job = new Succeeding_Job(1);

		$this->assertFalse($queue->push($job));
		$this->assertNull($job->get_id());
	}

	/** @return array<string, array{int, int}> */
	public static function push_delay_provider(): array
	{
		return [
			'no delay' => [0, 0],
			'future delay' => [900, 900],
			'negative delay is clamped to now' => [-3600, 0],
		];
	}

	/** @dataProvider push_delay_provider */
	public function test_push_applies_delay(int $delay, int $expected_offset): void
	{
		$captured = null;

		$queue = $this->make_queue(static function ($wpdb) use (&$captured) {
			$wpdb->insert_id = 7;
			$wpdb->shouldReceive('insert')->once()->andReturnUsing(
				static function (string $table, array $data) use (&$captured) {
					$captured = $data;

					return 1;
				}
			);
		});

		$this->assertSame(7, $queue->push(new Succeeding_Job(1), $delay));
		$this->assertEqualsWithDelta(
			time() + $expected_offset,
			strtotime($captured['available_at'] . ' UTC'),
			5
		);
	}

	// ---- push_many() ----

	public function test_push_many_empty_does_not_touch_the_database(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('query')->never();
		});

		$this->assertSame(0, $queue->push_many([]));
	}

	public function test_push_many_chunks_large_batches(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('query')->times(3)->andReturn(500, 500, 200);
		});

		$jobs = array_map(static fn (int $i) => new Succeeding_Job($i), range(1, 1200));

		$this->assertSame(1200, $queue->push_many($jobs));
	}

	/**
	 * The multi-row INSERT is assembled by hand, so a mismatch between the
	 * placeholder list and the value list would only surface as a runtime error
	 * against a real database. prepare_sql() rejects that mismatch here.
	 */
	public function test_push_many_binds_one_row_per_job(): void
	{
		$captured = null;

		$queue = $this->make_queue($this->capture_query($captured));

		$jobs = [
			(new Succeeding_Job(1))->on_queue('emails'),
			(new Succeeding_Job(2))->on_queue('emails'),
		];

		$this->assertSame(2, $queue->push_many($jobs, 60));

		$this->assertStringContainsString('INSERT INTO ' . self::JOBS_TABLE, $captured);
		$this->assertSame(2, substr_count($captured, "'emails'"), 'One bound queue value per job');
		$this->assertEqualsWithDelta(
			time() + 60,
			strtotime($this->first_quoted_datetime($captured) . ' UTC'),
			5
		);
	}

	public function test_push_many_counts_only_chunks_that_persisted(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('query')->times(3)->andReturn(500, false, 200);
		});

		$jobs = array_map(static fn (int $i) => new Succeeding_Job($i), range(1, 1200));

		$this->assertSame(700, $queue->push_many($jobs));
	}

	private function capture_query(?string &$captured): callable
	{
		return static function ($wpdb) use (&$captured) {
			$wpdb->shouldReceive('query')->once()->andReturnUsing(
				static function (string $query) use (&$captured) {
					$captured = $query;

					return 2;
				}
			);
		};
	}

	private function first_quoted_datetime(string $sql): string
	{
		preg_match("/'(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})'/", $sql, $matches);

		return $matches[1] ?? '';
	}

	// ---- pop() ----

	public function test_pop_returns_null_when_nothing_is_available(): void
	{
		$queue = $this->make_queue();

		$this->assertNull($queue->pop());
	}

	public function test_pop_reserves_and_rehydrates_the_job(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturnUsing($this->returns_candidates('10'));
			$wpdb->shouldReceive('get_row')->once()->andReturn(self::payload_row(10, 1));
		});

		$job = $queue->pop();

		$this->assertInstanceOf(Succeeding_Job::class, $job);
		$this->assertSame(10, $job->get_id(), 'Identity comes from the row, not the payload');
		$this->assertSame(1, $job->get_attempts(), 'Attempts come from the column, not the payload');

		$claims = $this->queries_matching('attempts = attempts + 1');
		$this->assertCount(1, $claims);
		$this->assertStringContainsString('WHERE id = 10 AND reserved_at IS NULL', $claims[0]);
	}

	public function test_pop_filters_by_queue(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturnUsing($this->returns_candidates('10'));
			$wpdb->shouldReceive('get_row')->once()->andReturn(self::payload_row(10, 1, 'emails'));
		});

		$queue->pop('emails');

		$candidate = $this->queries_matching('SELECT id FROM');
		$this->assertCount(1, $candidate);
		$this->assertStringContainsString("queue = 'emails'", $candidate[0]);
		$this->assertStringContainsString('ORDER BY available_at ASC, id ASC LIMIT 1', $candidate[0]);
	}

	public function test_pop_retries_when_another_worker_wins_the_claim(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->twice()->andReturnUsing($this->returns_candidates('10', '10'));
			// pop() reclaims first, so the claims are the second and third query:
			// the first loses the race and the second wins.
			$wpdb->shouldReceive('query')->times(3)->andReturn(0, 0, 1);
			$wpdb->shouldReceive('get_row')->once()->andReturn(self::payload_row(10, 2));
		});

		$this->assertInstanceOf(Succeeding_Job::class, $queue->pop());
	}

	public function test_pop_gives_up_after_the_claim_limit(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->times(25)->andReturnUsing(
				$this->returns_candidates(...array_fill(0, 25, '10'))
			);
			// One reclaim plus one losing claim per try, then pop() gives up
			// rather than spinning forever against a row it can never win.
			$wpdb->shouldReceive('query')->times(26)->andReturn(0);
			$wpdb->shouldReceive('get_row')->never();
		});

		$this->assertNull($queue->pop());
	}

	public function test_pop_reclaims_stale_reservations_before_looking_for_work(): void
	{
		$queue = $this->make_queue();

		$queue->pop();

		$this->assertCount(
			1,
			$this->queries_matching('SET reserved_at = NULL'),
			'The first pop of a request must reclaim'
		);
	}

	public function test_pop_throttles_reclaim_across_repeated_calls(): void
	{
		$queue = $this->make_queue();

		$queue->pop();
		$queue->pop();
		$queue->pop();

		$this->assertCount(
			1,
			$this->queries_matching('SET reserved_at = NULL'),
			'Reclaim must not run again inside the same reserve window'
		);
	}

	public function test_pop_retires_a_payload_it_cannot_resolve(): void
	{
		$row = new stdClass();
		$row->id = '10';
		$row->queue = 'default';
		$row->payload = 'this is not valid serialized data';
		$row->attempts = '1';

		$insert_captured = null;
		$delete_captured = null;

		$queue = $this->make_queue(function ($wpdb) use ($row, &$insert_captured, &$delete_captured) {
			$wpdb->shouldReceive('get_var')->twice()->andReturnUsing($this->returns_candidates('10'));
			$wpdb->shouldReceive('get_row')->once()->andReturn($row);
			$wpdb->shouldReceive('insert')->once()->andReturnUsing(
				static function (string $table, array $data) use (&$insert_captured) {
					$insert_captured = [$table, $data];

					return 1;
				}
			);
			$wpdb->shouldReceive('delete')->once()->andReturnUsing(
				static function (string $table, array $where) use (&$delete_captured) {
					$delete_captured = [$table, $where];

					return 1;
				}
			);
		});

		$this->assertNull($queue->pop());

		$this->assertSame(self::FAILURES_TABLE, $insert_captured[0]);
		$this->assertSame('default', $insert_captured[1]['queue']);
		$this->assertSame($row->payload, $insert_captured[1]['payload'], 'The raw payload is preserved for triage');
		$this->assertStringContainsString('Invalid_Job_Exception', $insert_captured[1]['exception']);

		$this->assertSame(self::JOBS_TABLE, $delete_captured[0]);
		$this->assertSame(['id' => 10], $delete_captured[1]);
	}

	/**
	 * A payload that throws on unserialize used to escape pop() and kill the run,
	 * leaving the row reserved to poison every later run.
	 */
	public function test_pop_retires_a_payload_that_throws_while_unserializing(): void
	{
		$row = new stdClass();
		$row->id = '11';
		$row->queue = 'default';
		$row->payload = 'O:8:"stdClass":1:{s:4:"self";O:23:"Definitely_Missing_Class":0:{}}';
		$row->attempts = '1';

		$deleted = null;

		$queue = $this->make_queue(function ($wpdb) use ($row, &$deleted) {
			$wpdb->shouldReceive('get_var')->twice()->andReturnUsing($this->returns_candidates('11'));
			$wpdb->shouldReceive('get_row')->once()->andReturn($row);
			$wpdb->shouldReceive('insert')->once()->andReturn(1);
			$wpdb->shouldReceive('delete')->once()->andReturnUsing(
				static function (string $table, array $where) use (&$deleted) {
					$deleted = $where;

					return 1;
				}
			);
		});

		$this->assertNull($queue->pop());
		$this->assertSame(['id' => 11], $deleted);
	}

	public function test_pop_leaves_the_row_alone_when_the_failure_insert_fails(): void
	{
		$row = new stdClass();
		$row->id = '10';
		$row->queue = 'default';
		$row->payload = 'corrupt';
		$row->attempts = '1';

		$queue = $this->make_queue(function ($wpdb) use ($row) {
			$wpdb->shouldReceive('get_var')->twice()->andReturnUsing($this->returns_candidates('10'));
			$wpdb->shouldReceive('get_row')->once()->andReturn($row);
			$wpdb->shouldReceive('insert')->once()->andReturn(false);
			$wpdb->shouldReceive('delete')->never();
		});

		$this->assertNull($queue->pop());
	}

	// ---- delete() ----

	/** @return array<string, array{?int, callable, bool}> */
	public static function delete_provider(): array
	{
		return [
			'null id returns false' => [null, static fn ($wpdb) => $wpdb->shouldReceive('delete')->never(), false],
			'db failure returns false' => [7, static fn ($wpdb) => $wpdb->shouldReceive('delete')->once()->andReturn(false), false],
			'no matching row still succeeds' => [7, static fn ($wpdb) => $wpdb->shouldReceive('delete')->once()->andReturn(0), true],
			'success returns true' => [7, static fn ($wpdb) => $wpdb->shouldReceive('delete')->once()->andReturn(1), true],
		];
	}

	/** @dataProvider delete_provider */
	public function test_delete(?int $id, callable $setup, bool $expected): void
	{
		$queue = $this->make_queue($setup);

		$job = new Succeeding_Job(1);
		if (null !== $id) {
			$job->set_id($id);
		}

		$this->assertSame($expected, $queue->delete($job));
	}

	// ---- release() ----

	public function test_release_without_an_id_does_not_touch_the_database(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('update')->never();
		});

		$this->assertFalse($queue->release(new Succeeding_Job(1)));
	}

	public function test_release_clears_the_reservation_and_re_dates_the_job(): void
	{
		$captured = null;

		$queue = $this->make_queue(static function ($wpdb) use (&$captured) {
			$wpdb->shouldReceive('update')->once()->andReturnUsing(
				static function (string $table, array $data, array $where, array $formats, array $where_formats) use (&$captured) {
					$captured = compact('table', 'data', 'where', 'formats', 'where_formats');

					return 1;
				}
			);
		});

		$job = new Succeeding_Job(1);
		$job->set_id(10);
		$job->set_attempts(2);

		$this->assertTrue($queue->release($job, 60));

		$this->assertSame(self::JOBS_TABLE, $captured['table']);
		$this->assertSame(['id' => 10], $captured['where']);
		$this->assertSame(2, $captured['data']['attempts'], 'The attempt count must be persisted');
		$this->assertNull($captured['data']['reserved_at'], 'Releasing must free the reservation');
		$this->assertCount(count($captured['data']), $captured['formats']);
		$this->assertEqualsWithDelta(
			time() + 60,
			strtotime($captured['data']['available_at'] . ' UTC'),
			5
		);
	}

	public function test_release_clamps_a_negative_delay(): void
	{
		$captured = null;

		$queue = $this->make_queue(static function ($wpdb) use (&$captured) {
			$wpdb->shouldReceive('update')->once()->andReturnUsing(
				static function (string $table, array $data) use (&$captured) {
					$captured = $data;

					return 1;
				}
			);
		});

		$job = new Succeeding_Job(1);
		$job->set_id(10);

		$queue->release($job, -900);

		$this->assertEqualsWithDelta(time(), strtotime($captured['available_at'] . ' UTC'), 5);
	}

	public function test_release_failure(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('update')->once()->andReturn(false);
		});

		$job = new Succeeding_Job(1);
		$job->set_id(10);

		$this->assertFalse($queue->release($job));
	}

	// ---- fail() ----

	public function test_fail_records_the_exception_then_removes_the_job(): void
	{
		$captured = null;

		$queue = $this->make_queue(static function ($wpdb) use (&$captured) {
			$wpdb->shouldReceive('insert')->once()->andReturnUsing(
				static function (string $table, array $data) use (&$captured) {
					$captured = [$table, $data];

					return 1;
				}
			);
			$wpdb->shouldReceive('delete')->once()->andReturn(1);
		});

		$job = (new Succeeding_Job(1))->on_queue('emails');
		$job->set_id(10);

		$this->assertTrue($queue->fail($job, new RuntimeException('boom', 7)));

		$this->assertSame(self::FAILURES_TABLE, $captured[0]);
		$this->assertSame('emails', $captured[1]['queue']);
		$this->assertStringContainsString('RuntimeException: boom (#7)', $captured[1]['exception']);
		$this->assertStringContainsString('#0', $captured[1]['exception'], 'The trace is kept for triage');
	}

	public function test_fail_keeps_the_job_queued_when_the_failure_insert_fails(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('insert')->once()->andReturn(false);
			$wpdb->shouldReceive('delete')->never();
		});

		$job = new Succeeding_Job(1);
		$job->set_id(10);

		$this->assertFalse($queue->fail($job, new RuntimeException('test')));
	}

	public function test_fail_reports_failure_when_the_job_cannot_be_removed(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('insert')->once()->andReturn(1);
			$wpdb->shouldReceive('delete')->once()->andReturn(false);
		});

		$job = new Succeeding_Job(1);
		$job->set_id(10);

		$this->assertFalse($queue->fail($job, new RuntimeException('test')));
	}

	// ---- count() / count_available() / is_empty() ----

	public function test_count_all_queues(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturnUsing($this->recording(static fn () => '5'));
		});

		$this->assertSame(5, $queue->count());
		$this->assertStringNotContainsString('queue =', $this->queries[0]);
	}

	public function test_count_named_queue(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturnUsing($this->recording(static fn () => '2'));
		});

		$this->assertSame(2, $queue->count('emails'));
		$this->assertStringContainsString("queue = 'emails'", $this->queries[0]);
	}

	public function test_count_treats_a_missing_result_as_zero(): void
	{
		$queue = $this->make_queue();

		$this->assertSame(0, $queue->count());
	}

	public function test_count_available_excludes_reserved_and_future_jobs(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturnUsing($this->recording(static fn () => '4'));
		});

		$this->assertSame(4, $queue->count_available());

		$sql = $this->queries[0];
		$this->assertStringContainsString('reserved_at IS NULL', $sql);
		$this->assertStringContainsString('available_at <=', $sql);
	}

	public function test_count_available_named_queue(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturnUsing($this->recording(static fn () => '1'));
		});

		$this->assertSame(1, $queue->count_available('emails'));
		$this->assertStringContainsString("queue = 'emails'", $this->queries[0]);
	}

	/** @return array<string, array{string, bool}> */
	public static function is_empty_provider(): array
	{
		return [
			'no rows' => ['0', true],
			'some rows' => ['5', false],
		];
	}

	/** @dataProvider is_empty_provider */
	public function test_is_empty(string $count, bool $expected): void
	{
		$queue = $this->make_queue(static function ($wpdb) use ($count) {
			$wpdb->shouldReceive('get_var')->once()->andReturn($count);
		});

		$this->assertSame($expected, $queue->is_empty());
	}

	// ---- count_failed() ----

	/** @return array<string, array{?string, int}> */
	public static function count_failed_provider(): array
	{
		return [
			'no failures' => [null, 0],
			'some failures' => ['3', 3],
		];
	}

	/** @dataProvider count_failed_provider */
	public function test_count_failed(?string $raw, int $expected): void
	{
		$queue = $this->make_queue(static function ($wpdb) use ($raw) {
			$wpdb->shouldReceive('get_var')->once()->andReturn($raw);
		});

		$this->assertSame($expected, $queue->count_failed());
	}

	// ---- purge() / purge_failed() ----

	/** @return array<string, array{?string, int|false, int}> */
	public static function purge_provider(): array
	{
		return [
			'all queues' => [null, 5, 5],
			'named queue' => ['emails', 3, 3],
			'query failure' => [null, false, 0],
		];
	}

	/** @dataProvider purge_provider */
	public function test_purge(?string $queue_name, int|false $query_result, int $expected): void
	{
		$queue = $this->make_queue(function ($wpdb) use ($query_result) {
			$wpdb->shouldReceive('query')->once()->andReturnUsing($this->recording(static fn () => $query_result));
		});

		$this->assertSame($expected, $queue->purge($queue_name));
		$this->assertStringContainsString('DELETE FROM ' . self::JOBS_TABLE, $this->queries[0]);
	}

	/** @dataProvider purge_provider */
	public function test_purge_failed(?string $queue_name, int|false $query_result, int $expected): void
	{
		$queue = $this->make_queue(function ($wpdb) use ($query_result) {
			$wpdb->shouldReceive('query')->once()->andReturnUsing($this->recording(static fn () => $query_result));
		});

		$this->assertSame($expected, $queue->purge_failed($queue_name));
		$this->assertStringContainsString('DELETE FROM ' . self::FAILURES_TABLE, $this->queries[0]);
	}

	public function test_purge_scopes_to_the_named_queue(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('query')->once()->andReturnUsing($this->recording(static fn () => 3));
		});

		$queue->purge('emails');

		$this->assertStringContainsString("WHERE queue = 'emails'", $this->queries[0]);
	}

	// ---- reclaim() ----

	/** @return array<string, array{?string, int}> */
	public static function reclaim_provider(): array
	{
		return [
			'all queues' => [null, 2],
			'named queue' => ['emails', 1],
		];
	}

	/** @dataProvider reclaim_provider */
	public function test_reclaim(?string $queue_name, int $expected): void
	{
		$queue = $this->make_queue(function ($wpdb) use ($expected) {
			$wpdb->shouldReceive('query')->once()->andReturnUsing($this->recording(static fn () => $expected));
		});

		$this->assertSame($expected, $queue->reclaim($queue_name));

		$sql = $this->queries[0];
		$this->assertStringContainsString('SET reserved_at = NULL', $sql);
		$this->assertStringContainsString('reserved_at IS NOT NULL', $sql);

		if (null !== $queue_name) {
			$this->assertStringContainsString("queue = '{$queue_name}'", $sql);
		}
	}

	public function test_reclaim_reports_zero_on_query_failure(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('query')->once()->andReturn(false);
		});

		$this->assertSame(0, $queue->reclaim());
	}

	// ---- retry_failed() ----

	public function test_retry_failed_does_nothing_when_there_are_no_failures(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn(null);
			$wpdb->shouldReceive('query')->never();
		});

		$this->assertSame(0, $queue->retry_failed());
	}

	public function test_retry_failed_moves_rows_back_with_a_fresh_budget(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn('10');
			$wpdb->shouldReceive('query')->twice()->andReturnUsing($this->recording(static fn () => 4));
		});

		$this->assertSame(4, $queue->retry_failed());

		[$insert, $delete] = $this->queries;
		$this->assertStringContainsString('INSERT INTO ' . self::JOBS_TABLE, $insert);
		$this->assertStringContainsString('SELECT queue, payload, 0,', $insert, 'Attempts must reset');
		$this->assertStringContainsString('WHERE id <= 10', $insert, 'Only rows present at the start move');
		$this->assertStringContainsString('DELETE FROM ' . self::FAILURES_TABLE, $delete);
		$this->assertStringContainsString('WHERE id <= 10', $delete);
	}

	public function test_retry_failed_scopes_to_the_named_queue(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn('10');
			$wpdb->shouldReceive('query')->twice()->andReturnUsing($this->recording(static fn () => 3));
		});

		$this->assertSame(3, $queue->retry_failed('emails'));

		foreach ($this->queries as $sql) {
			$this->assertStringContainsString("queue = 'emails'", $sql);
		}
	}

	public function test_retry_failed_keeps_the_failures_when_the_move_fails(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_var')->once()->andReturn('10');
			$wpdb->shouldReceive('query')->once()->andReturnUsing($this->recording(static fn () => false));
		});

		$this->assertSame(0, $queue->retry_failed());
		$this->assertCount(1, $this->queries, 'The DELETE must not run when the INSERT failed');
	}

	// ---- list_failed() ----

	public function test_list_failed_returns_rows_newest_first(): void
	{
		$row = new stdClass();
		$row->id = '1';
		$row->queue = 'default';
		$row->exception = 'RuntimeException: boom';
		$row->failed_at = '2026-07-13 00:00:00';

		$queue = $this->make_queue(function ($wpdb) use ($row) {
			$wpdb->shouldReceive('get_results')->once()->andReturnUsing($this->recording(static fn () => [$row]));
		});

		$this->assertSame([$row], $queue->list_failed());
		$this->assertStringContainsString('ORDER BY failed_at DESC, id DESC', $this->queries[0]);
	}

	public function test_list_failed_returns_an_array_when_the_query_fails(): void
	{
		$queue = $this->make_queue(static function ($wpdb) {
			$wpdb->shouldReceive('get_results')->once()->andReturn(null);
		});

		$this->assertSame([], $queue->list_failed());
	}

	public function test_list_failed_scopes_to_the_named_queue(): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_results')->once()->andReturnUsing($this->recording(static fn () => []));
		});

		$queue->list_failed('emails');

		$this->assertStringContainsString("WHERE queue = 'emails'", $this->queries[0]);
	}

	/** @return array<string, array{int, int, string}> */
	public static function list_failed_clamping_provider(): array
	{
		return [
			'zero limit clamped to 1' => [0, 0, 'LIMIT 1 OFFSET 0'],
			'negative limit clamped to 1' => [-5, 0, 'LIMIT 1 OFFSET 0'],
			'negative offset clamped to 0' => [10, -5, 'LIMIT 10 OFFSET 0'],
			'normal values pass through' => [50, 10, 'LIMIT 50 OFFSET 10'],
		];
	}

	/** @dataProvider list_failed_clamping_provider */
	public function test_list_failed_clamps_pagination(int $limit, int $offset, string $expected_sql): void
	{
		$queue = $this->make_queue(function ($wpdb) {
			$wpdb->shouldReceive('get_results')->once()->andReturnUsing($this->recording(static fn () => []));
		});

		$queue->list_failed(null, $limit, $offset);

		$this->assertStringContainsString($expected_sql, $this->queries[0]);
	}
}
