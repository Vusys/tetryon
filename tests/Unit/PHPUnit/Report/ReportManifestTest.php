<?php

declare(strict_types=1);

namespace Vusys\Tetryon\Tests\Unit\PHPUnit\Report;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Vusys\Tetryon\Core\Selector\ElementNotFoundException;
use Vusys\Tetryon\Core\Selector\ResolutionAttempt;
use Vusys\Tetryon\PHPUnit\Report\Moment;
use Vusys\Tetryon\PHPUnit\Report\ReportManifest;
use Vusys\Tetryon\PHPUnit\Report\TestRecording;

#[CoversClass(ReportManifest::class)]
final class ReportManifestTest extends TestCase
{
    public function test_it_summarises_pass_fail_counts(): void
    {
        $manifest = ReportManifest::build([
            $this->recording('A::test_one', passed: true),
            $this->recording('A::test_two', passed: false),
            $this->recording('A::test_three', passed: true),
        ], [['a.webp'], ['b.webp'], ['c.webp']], [null, 'diagnostics/a-test-two', null]);

        self::assertSame(['total' => 3, 'passed' => 2, 'failed' => 1], $manifest['summary']);
    }

    public function test_it_stamps_suite_position_from_array_order(): void
    {
        $manifest = ReportManifest::build([
            $this->recording('A::test_one'),
            $this->recording('A::test_two'),
        ], [['a.webp'], ['b.webp']], [null, null]);

        self::assertSame(1, $this->test($manifest, 0)['index']);
        self::assertSame(2, $this->test($manifest, 1)['index']);
        self::assertSame(2, $this->test($manifest, 0)['total']);
    }

    public function test_it_groups_tests_by_folder_below_the_shared_namespace_then_class(): void
    {
        $manifest = ReportManifest::build([
            $this->recording('Tests\Browser\Auth\LoginFlowTest::test_one'),
            $this->recording('Tests\Browser\DataSets\Fields\ApiKeysTest::test_two'),
            $this->recording('not a method id'),
        ], [['a.webp'], ['b.webp'], ['c.webp']], [null, null, null]);

        self::assertSame(['Auth', 'Login flow'], $this->test($manifest, 0)['group']);
        self::assertSame(['Data sets / Fields', 'Api keys'], $this->test($manifest, 1)['group']);
        self::assertSame([], $this->test($manifest, 2)['group']);
    }

    public function test_a_folder_split_up_by_its_subfolders_is_listed_once(): void
    {
        $manifest = ReportManifest::build([
            $this->recording('Tests\\Browser\\Orders\\ListTest::test_one'),
            $this->recording('Tests\\Browser\\Orders\\Refunds\\ShowTest::test_two'),
            $this->recording('Tests\\Browser\\Orders\\SearchTest::test_three'),
            $this->recording('Tests\\Browser\\Users\\ListTest::test_four'),
        ], [['1.webp'], ['2.webp'], ['3.webp'], ['4.webp']], [null, null, null, null]);

        $tests = array_map(fn (int $index): array => $this->test($manifest, $index), range(0, 3));

        self::assertSame([['Orders', 'List'], ['Orders', 'Search'], ['Orders / Refunds', 'Show'], ['Users', 'List']], array_column($tests, 'group'));
        self::assertSame([1, 2, 3, 4], array_column($tests, 'index'));
    }

    public function test_it_groups_one_folder_of_tests_by_class_alone(): void
    {
        $manifest = ReportManifest::build([
            $this->recording('Tests\Browser\Auth\LoginFlowTest::test_one'),
            $this->recording('Tests\Browser\Auth\LogoutTest::test_two'),
        ], [['a.webp'], ['b.webp']], [null, null]);

        self::assertSame(['Login flow'], $this->test($manifest, 0)['group']);
        self::assertSame(['Logout'], $this->test($manifest, 1)['group']);
    }

    public function test_it_attaches_the_screenshot_path_per_moment(): void
    {
        $manifest = ReportManifest::build(
            [$this->recording('A::test_one')],
            [['screenshots/a/000.webp']],
            [null],
        );

        self::assertSame('screenshots/a/000.webp', $this->moment($manifest, 0, 0)['src']);
    }

    public function test_it_carries_the_selector_trace_when_present(): void
    {
        $failure = new ElementNotFoundException('Save changes', [
            new ResolutionAttempt('label text', 0),
            new ResolutionAttempt('ARIA name', 0),
        ]);
        $moment = new Moment(
            screenshot: 'bytes',
            caption: 'Click "Save changes"',
            stepIndex: 2,
            progress: 1,
            durationMs: 0,
            outcome: 'failed',
            selectorFailure: $failure,
        );
        $recording = new TestRecording('A::test_one', 'Test one', false, [$moment]);

        $manifest = ReportManifest::build([$recording], [['a.webp']], [null]);

        $trace = $this->moment($manifest, 0, 0)['selectorTrace'];
        self::assertIsArray($trace);
        self::assertSame('Save changes', $trace['target']);
        self::assertSame([
            ['description' => 'label text', 'matchCount' => 0],
            ['description' => 'ARIA name', 'matchCount' => 0],
        ], $trace['attempts']);
    }

    public function test_it_carries_no_selector_trace_when_absent(): void
    {
        $manifest = ReportManifest::build([$this->recording('A::test_one')], [['a.webp']], [null]);

        self::assertNull($this->moment($manifest, 0, 0)['selectorTrace']);
    }

    public function test_it_carries_the_assertion_calls_a_moment_proved(): void
    {
        $moment = new Moment(
            screenshot: 'bytes',
            caption: 'Sees "1 item left"',
            stepIndex: 2,
            progress: 2,
            durationMs: 0,
            verified: true,
            assertions: ['assertSee("1 item left")', 'assertValue(".new-todo", "")'],
        );
        $recording = new TestRecording('A::test_one', 'Test one', true, [$moment]);

        $manifest = ReportManifest::build([$recording], [['a.webp']], [null]);

        self::assertSame(
            ['assertSee("1 item left")', 'assertValue(".new-todo", "")'],
            $this->moment($manifest, 0, 0)['assertions'],
        );
    }

    public function test_it_carries_capture_time_and_gesture_overlay(): void
    {
        $overlay = ['x' => 10, 'y' => 20, 'w' => 100, 'h' => 30, 'vw' => 800, 'vh' => 600, 'options' => ['Red', 'Green'], 'selected' => 'Green'];
        $moment = new Moment(screenshot: 'bytes', caption: 'Pick a colour', stepIndex: 1, progress: 0, durationMs: 0, atMs: 1234, overlay: $overlay);

        $manifest = ReportManifest::build([new TestRecording('A::test_one', 'Test one', true, [$moment])], [['a.webp']], [null]);

        self::assertSame(1234, $this->moment($manifest, 0, 0)['atMs']);
        self::assertSame($overlay, $this->moment($manifest, 0, 0)['overlay']);
    }

    public function test_it_marks_key_and_in_between_moments(): void
    {
        $key = new Moment(screenshot: 'bytes', caption: 'Beat 1', stepIndex: 1, progress: 0, durationMs: 0);
        $between = new Moment(screenshot: 'bytes', caption: 'Beat 1', stepIndex: 1, progress: 0, durationMs: 0, key: false);

        $manifest = ReportManifest::build([new TestRecording('A::test_one', 'Test one', true, [$key, $between])], [['a.webp', 'b.webp']], [null]);

        self::assertTrue($this->moment($manifest, 0, 0)['key']);
        self::assertFalse($this->moment($manifest, 0, 1)['key']);
    }

    public function test_it_carries_an_empty_assertion_list_by_default(): void
    {
        $manifest = ReportManifest::build([$this->recording('A::test_one')], [['a.webp']], [null]);

        self::assertSame([], $this->moment($manifest, 0, 0)['assertions']);
    }

    public function test_it_derives_total_steps_from_the_moments_captured(): void
    {
        $moments = [
            new Moment(screenshot: 'bytes', caption: 'Beat 1', stepIndex: 1, progress: 0, durationMs: 0),
            new Moment(screenshot: 'bytes', caption: 'Beat 1 · 5ms', stepIndex: 1, progress: 1, durationMs: 5),
            new Moment(screenshot: 'bytes', caption: 'Beat 2', stepIndex: 2, progress: 1, durationMs: 0),
            new Moment(screenshot: 'bytes', caption: 'Beat 2 · 5ms', stepIndex: 2, progress: 2, durationMs: 5),
        ];
        $recording = new TestRecording('A::test_one', 'Test one', true, $moments);

        $manifest = ReportManifest::build([$recording], [['a.webp', 'b.webp', 'c.webp', 'd.webp']], [null]);

        self::assertSame(2, $this->test($manifest, 0)['totalSteps']);
        self::assertSame(2, $this->moment($manifest, 0, 3)['totalSteps']);
    }

    public function test_it_derives_zero_total_steps_when_nothing_was_captured(): void
    {
        $recording = new TestRecording('A::test_one', 'Test one', true, []);

        $manifest = ReportManifest::build([$recording], [[]], [null]);

        self::assertSame(0, $this->test($manifest, 0)['totalSteps']);
    }

    private function recording(string $testId, bool $passed = true): TestRecording
    {
        $moment = new Moment(
            screenshot: 'bytes',
            caption: 'A step',
            stepIndex: 1,
            progress: 1,
            durationMs: 10,
        );

        return new TestRecording($testId, $testId, $passed, [$moment]);
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function test(array $manifest, int $index): array
    {
        $tests = $manifest['tests'];
        self::assertIsArray($tests);
        $test = $tests[$index];
        self::assertIsArray($test);

        return $test;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    private function moment(array $manifest, int $testIndex, int $momentIndex): array
    {
        $moments = $this->test($manifest, $testIndex)['moments'];
        self::assertIsArray($moments);
        $moment = $moments[$momentIndex];
        self::assertIsArray($moment);

        return $moment;
    }

    public function test_steps_outline_the_recording_without_gaps(): void
    {
        $moment = static fn (int $step, ?string $label, int $atMs, ?string $outcome = null): Moment => new Moment('', 'x', $step, 0, 0, outcome: $outcome === null ? null : 'failed', atMs: $atMs, step: $label);
        $recording = new TestRecording('A::test', 'A', false, [
            $moment(0, null, 10),
            $moment(1, 'Open', 50),
            $moment(1, 'Open', 900),
            $moment(2, 'Save', 1000),
            $moment(2, 'Save', 1300, 'failed'),
        ]);

        $manifest = ReportManifest::build([$recording], [['a', 'a', 'a', 'a', 'a']], [null]);

        self::assertIsArray($manifest['tests']);
        self::assertIsArray($manifest['tests'][0]);
        self::assertSame([
            ['index' => 0, 'label' => 'Start', 'actor' => null, 'startMs' => 10, 'endMs' => 50, 'failed' => false],
            ['index' => 1, 'label' => 'Open', 'actor' => null, 'startMs' => 50, 'endMs' => 1000, 'failed' => false],
            ['index' => 2, 'label' => 'Save', 'actor' => null, 'startMs' => 1000, 'endMs' => 1300, 'failed' => true],
        ], $manifest['tests'][0]['steps']);
    }
}
