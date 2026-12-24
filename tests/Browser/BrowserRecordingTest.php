<?php

declare(strict_types=1);

namespace Vusys\Tetryon\Tests\Browser;

use Override;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Vusys\Tetryon\Core\Config\Configuration;
use Vusys\Tetryon\Core\Config\Timeouts;
use Vusys\Tetryon\Core\Selector\ElementNotFoundException;
use Vusys\Tetryon\Firefox\Exception\FirefoxBinaryNotFoundException;
use Vusys\Tetryon\Firefox\FirefoxBiDiDriver;
use Vusys\Tetryon\Firefox\FirefoxBinary;
use Vusys\Tetryon\Firefox\LaunchOptions;
use Vusys\Tetryon\PHPUnit\Browser;
use Vusys\Tetryon\PHPUnit\Report\Moment;
use Vusys\Tetryon\PHPUnit\Report\ReportRenderer;
use Vusys\Tetryon\PHPUnit\Report\TestRecording;
use Vusys\Tetryon\Tests\Support\StaticSiteServer;

/**
 * Verifies a failing gesture or assertion captures a diagnostic moment (with
 * the selector trace, when available) in the recording's report, and that
 * the beat it happened in doesn't also get a redundant neutral "after"
 * moment on top of the failure — driven against a real Firefox, since
 * {@see FirefoxBiDiDriver} is final and cannot be doubled.
 */
final class BrowserRecordingTest extends TestCase
{
    private ?StaticSiteServer $server = null;

    private ?FirefoxBiDiDriver $driver = null;

    private string $reportPath = '';

    #[Override]
    protected function setUp(): void
    {
        try {
            new FirefoxBinary()->locate(getenv('TETRYON_FIREFOX_BINARY') ?: null);
        } catch (FirefoxBinaryNotFoundException) {
            self::markTestSkipped('Firefox is not installed; skipping recording test.');
        }

        $this->server = StaticSiteServer::start(__DIR__.'/../Fixtures/static-site');
        $this->reportPath = sys_get_temp_dir().'/tetryon-recording-'.bin2hex(random_bytes(4));
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->driver?->stop();
        $this->server?->stop();
        self::deleteTree($this->reportPath);
    }

    public function test_a_failing_gesture_captures_the_selector_trace_and_rethrows(): void
    {
        $configuration = $this->startBrowser();
        $browser = new Browser($this->driver ?? self::fail('Driver did not start.'), $configuration)
            ->recording('A failing step');

        try {
            $browser->beat('Click "Does not exist"', fn (Browser $b): Browser => $b->click('Does not exist'));
            self::fail('Expected an ElementNotFoundException.');
        } catch (ElementNotFoundException) {
            // expected — the recording must still see this and rethrow it.
        }

        $recording = $browser->finishedRecording('BrowserRecordingTest::test_a_failing_gesture', false, null, 'A failing step')
            ?? self::fail('Expected a recording.');
        $moments = $this->withoutWaits($recording);

        self::assertFalse($recording->passed);
        // before-frame, failure-frame, closing "Failed" frame — no redundant
        // neutral closing moment sandwiched in after the failure.
        self::assertCount(3, $moments);

        $failureMoment = $moments[1];
        self::assertSame('failed', $failureMoment->outcome);
        self::assertNotNull($failureMoment->selectorFailure);
        self::assertSame('Does not exist', $failureMoment->selectorFailure->target);
        self::assertNotEmpty($failureMoment->selectorFailure->attempts);

        $closingMoment = $moments[2];
        self::assertSame('Failed', $closingMoment->caption);
        self::assertSame('failed', $closingMoment->outcome);

        $indexPath = ReportRenderer::render([$recording], $this->reportPath, $configuration)
            ?? self::fail('Expected the report to render.');
        $html = (string) file_get_contents($indexPath);
        self::assertStringContainsString('"target":"Does not exist"', $html);
    }

    public function test_a_failing_assertion_captures_its_own_moment_and_rethrows(): void
    {
        $configuration = $this->startBrowser();
        $browser = new Browser($this->driver ?? self::fail('Driver did not start.'), $configuration)
            ->recording('A failing assertion');

        try {
            $browser->beat(
                'Look for text that is not on the page',
                fn (Browser $b): Browser => $b->assertSee('This text does not appear anywhere on the page'),
            );
            self::fail('Expected an ExpectationFailedException.');
        } catch (ExpectationFailedException) {
            // expected — the recording must still see this and rethrow it.
        }

        $recording = $browser->finishedRecording('BrowserRecordingTest::test_a_failing_assertion', false, null, 'A failing assertion')
            ?? self::fail('Expected a recording.');
        $moments = $this->withoutWaits($recording);

        self::assertFalse($recording->passed);
        // before-frame, failure-frame, closing "Failed" frame — same shape as
        // a failing gesture: no redundant neutral moment after the failure.
        self::assertCount(3, $moments);

        $failureMoment = $moments[1];
        self::assertSame('failed', $failureMoment->outcome);
        self::assertSame(
            'Expected: "This text does not appear anywhere on the page" is shown',
            $failureMoment->caption,
        );
        self::assertSame(['assertSee("This text does not appear anywhere on the page")'], $failureMoment->assertions);
        self::assertNull($failureMoment->selectorFailure);

        $closingMoment = $moments[2];
        self::assertSame('Failed', $closingMoment->caption);
        self::assertSame('failed', $closingMoment->outcome);
    }

    public function test_a_beat_runs_its_gesture_even_when_recording_was_never_turned_on(): void
    {
        $configuration = $this->startBrowser();
        $browser = new Browser($this->driver ?? self::fail('Driver did not start.'), $configuration);

        // No ->recording() call at all — beat() must still run its body;
        // recording only ever changes whether the gesture is photographed,
        // never whether it happens.
        $browser->beat('Follow the link', fn (Browser $b): Browser => $b->click('Next page'))
            ->assertSee('The second page');

        self::assertNull(
            $browser->finishedRecording('BrowserRecordingTest::test_a_beat_runs_without_recording', true, null, 'unused'),
        );
    }

    public function test_a_slow_step_is_recorded_as_the_frames_it_went_through(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        $browser->beat('Save', fn (Browser $b): Browser => $b->click('Save')->waitForText('Saved'));

        // Idle → "Saving…" → "Saved": the in-between state only exists
        // while waitForText() is still polling, so it is in the recording
        // only because a wait photographs the page each time it comes up empty.
        self::assertGreaterThanOrEqual(3, count($this->distinctImages($browser)));
    }

    public function test_a_beat_closes_on_a_frame_that_has_stopped_changing(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        // No wait and no assertion in the body: click() returns before the
        // panel's fade has begun, so nothing but the beat's own settling
        // stands between this and a closing frame identical to the opening one.
        $browser->beat('Reveal the panel', fn (Browser $b): Browser => $b->click('Reveal'));

        // Long enough for the fade to finish, so the recording's last moment
        // (taken as it is finished) is the fully revealed panel.
        usleep(600_000);
        $moments = $this->finished($browser)->moments;
        $closing = $moments[count($moments) - 2];

        self::assertSame('Reveal the panel', $closing->caption);
        self::assertGreaterThan(0, $closing->durationMs);
        self::assertNotSame($moments[0]->screenshot, $closing->screenshot);
        self::assertSame($moments[count($moments) - 1]->screenshot, $closing->screenshot);
    }

    public function test_choosing_a_select_option_records_the_options_and_the_choice(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        $browser->beat('Pick a colour', fn (Browser $b): Browser => $b->select('Colour', 'Green'));

        $overlays = array_values(array_filter(array_map(
            static fn (Moment $moment): ?array => $moment->overlay,
            $this->finished($browser)->moments,
        )));

        // The native option list never opens — select() sets the value by
        // script — so the report draws it from these: once as the gesture
        // lands, once more with the choice made.
        self::assertCount(2, $overlays);
        self::assertSame(['Red', 'Green', 'Blue'], $overlays[0]['options']);
        self::assertSame('Red', $overlays[0]['selected']);
        self::assertSame('Green', $overlays[1]['selected']);
        self::assertGreaterThan(0, $overlays[0]['w']);
        self::assertGreaterThan(0, $overlays[0]['vw']);
    }

    public function test_a_beat_inside_a_beat_is_part_of_the_outer_one(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        $browser->beat('Pick colours', fn (Browser $b): Browser => $b
            ->beat('Pick green', fn (Browser $inner): Browser => $inner->select('Colour', 'Green'))
            ->select('Colour', 'Blue'));

        $moments = $this->finished($browser)->moments;
        $captions = array_map(static fn (Moment $moment): string => $moment->caption, $moments);

        // One step, every frame under the outer label — including the
        // gesture after the inner beat, which used to lose its label.
        self::assertSame([1], array_values(array_unique(array_map(static fn (Moment $moment): int => $moment->stepIndex, $moments))));
        self::assertSame([], array_values(array_filter($captions, static fn (string $caption): bool => str_contains($caption, 'Pick green'))));
        self::assertSame('Pick colours', $moments[0]->caption);
        $blue = array_values(array_filter($moments, static fn (Moment $moment): bool => ($moment->overlay['selected'] ?? null) === 'Blue'));
        self::assertCount(1, $blue);
        self::assertSame('Pick colours', $blue[0]->caption);
    }

    public function test_a_selector_assertion_is_captioned_with_the_element_name(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        $browser->assertSelected('#colour', 'Red')    // a selector: captioned by its label
            ->assertSelected('Colour', 'Red')          // already a name: used as it is
            ->assertVisible('#panel')                  // no label: its own text
            ->assertExpression('document.title === "Recording"', 'The title changed.', label: 'The page is titled Recording');

        $moments = $this->finished($browser)->moments;

        self::assertSame('“Colour” has "Red" selected', $moments[0]->caption);
        self::assertSame(['assertSelected("#colour", "Red")'], $moments[0]->assertions);
        self::assertSame('“Colour” has "Red" selected', $moments[1]->caption);
        self::assertSame('“Revealed panel” is visible', $moments[2]->caption);
        self::assertSame('The page is titled Recording', $moments[3]->caption);
        self::assertSame(['assertExpression("document.title === "Recording"")'], $moments[3]->assertions);
    }

    public function test_a_proof_marks_what_it_matched(): void
    {
        $browser = $this->recordingBrowser('/recording.html');
        $browser->evaluate('document.body.insertAdjacentHTML("beforeend",'
            .' `<p hidden>Total: 42</p><p id="total" style="margin:0"><b>Total</b>: 42 items</p><p id="caps" style="text-transform:uppercase">loud words</p><div id="tall" style="height:3000px"></div><p>Far below</p>`)');
        $rect = static fn (string $id): string => "(() => { const r = document.getElementById('{$id}').getBoundingClientRect(); return [r.x, r.y, r.width, r.height].map(Math.round).join() })()";
        $total = $browser->evaluate($rect('total'));
        $colour = $browser->evaluate($rect('colour'));

        $browser->assertSee('42 items')
            ->assertSee('Total: 42')
            ->assertSee('LOUD')
            ->assertSelected('Colour', 'Red')
            ->assertVisible('#tall')
            ->assertSee('Far below')
            ->assertPathIs('/recording.html')
            ->assertDontSee('Nowhere');

        $marks = array_map(static fn (Moment $moment): array => $moment->overlay ?? [], $this->finished($browser)->moments);
        $box = static fn (array $mark): string => implode(',', array_map(static fn (string $key): int => is_numeric($mark[$key]) ? (int) round((float) $mark[$key]) : -1, ['x', 'y', 'w', 'h']));

        // Only the words, on the line of the visible paragraph and not the hidden one.
        self::assertGreaterThan(0, $marks[0]['w']);
        self::assertLessThan(200, $marks[0]['w']);
        self::assertTrue($marks[0]['proof']);
        // Words split across elements: the smallest element that has them all.
        self::assertSame($total, $box($marks[1]));
        self::assertGreaterThan(0, $marks[2]['w']);
        self::assertSame($colour, $box($marks[3]));
        // Bigger than the view, so its middle is out of sight but it isn't.
        self::assertEqualsWithDelta(3000, $marks[4]['h'], 1);
        self::assertSame(
            ['On the page, outside this view', 'Address: /recording.html', 'Not on the page: "Nowhere"'],
            array_column(array_slice($marks, 5, 3), 'note'),
        );
    }

    public function test_each_gesture_says_what_it_does(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        $browser->beat('Fill in the form', fn (Browser $b): Browser => $b
            ->fill('#email', 'a@example.com')
            ->select('Colour', 'Green')
            ->press('Reveal'));

        $moments = $this->finished($browser)->moments;
        self::assertSame(
            ['Fill “Email” with "a@example.com"', 'Choose "Green" from “Colour”', 'Choose "Green" from “Colour”', 'Press “Reveal”'],
            $this->gestures($moments),
        );
        self::assertSame(['Fill in the form'], array_values(array_unique(array_map(static fn (Moment $moment): ?string => $moment->step, $moments))));
    }

    public function test_a_password_never_reaches_the_recording(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        $browser->beat('Log in', fn (Browser $b): Browser => $b->fill('Password', 'hunter2')->type('#secret', 'hunter2'));

        $moments = $this->finished($browser)->moments;
        self::assertSame(['Fill “Password” with "••••••"', 'Type "••••••" into “Password”'], $this->gestures($moments));
        foreach ($moments as $moment) {
            self::assertStringNotContainsString('hunter2', $moment->caption.$moment->action);
        }
    }

    public function test_a_long_wait_says_what_it_is_waiting_for_even_on_a_still_page(): void
    {
        $browser = $this->recordingBrowser('/recording.html');
        $browser->evaluate('setTimeout(() => { document.title = "Done" }, 900)');

        $browser->beat('Let it finish', fn (Browser $b): Browser => $b
            ->waitForExpression('document.title === "Done"', label: 'the title to change'));

        $waits = array_values(array_filter($this->finished($browser)->moments, static fn (Moment $moment): bool => $moment->waiting));
        self::assertCount(1, $waits);
        self::assertSame('Waiting for: the title to change', $waits[0]->action);
        self::assertFalse($waits[0]->key);
    }

    public function test_an_assertion_takes_a_label_and_shortens_a_uuid(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        $browser->assertVisible('#panel', label: 'The panel is there')
            ->assertDontSee('12345678-1234-4234-8234-123456789abc');

        $moments = $this->finished($browser)->moments;
        self::assertSame('The panel is there', $moments[0]->caption);
        self::assertSame(['assertVisible("#panel")'], $moments[0]->assertions);
        self::assertSame('"12345678…" is not shown', $moments[1]->caption);
        self::assertSame(['assertDontSee("12345678-1234-4234-8234-123456789abc")'], $moments[1]->assertions);
    }

    public function test_a_claim_is_recorded_with_its_code_and_who_was_there(): void
    {
        $browser = $this->recordingBrowser('/recording.html')->as('Reviewer')
            ->prove('One is one', fn () => self::assertSame(1, 1));

        $moments = $browser->finishedRecording('t', true, null, 'x')->moments ?? [];
        $moment = array_find($moments, static fn (Moment $moment): bool => $moment->verified);

        self::assertSame('One is one', $moment?->caption);
        self::assertSame('Reviewer', $moment->actor);
        self::assertTrue($moment->verified);
        self::assertSame(['proof' => true, 'claim' => 'One is one', 'checks' => 1], $moment->overlay);
        self::assertSame(['self::assertSame(1, 1)'], $moment->assertions);
    }

    public function test_a_false_claim_is_recorded_with_why_it_failed(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        try {
            $browser->prove('One is two', fn () => self::assertSame(2, 1));
            self::fail('Expected the claim to fail.');
        } catch (ExpectationFailedException) {
            // expected: recorded and rethrown.
        }

        $moments = $browser->finishedRecording('t', false, null, 'x')->moments ?? [];
        $moment = array_find($moments, static fn (Moment $moment): bool => $moment->outcome === 'failed');

        self::assertSame('Expected: One is two', $moment?->caption);
        self::assertFalse($moment->verified);
        self::assertSame(['self::assertSame(2, 1)'], $moment->assertions);
        self::assertSame('Failed asserting that 1 is identical to 2.', $moment->overlay['failure'] ?? null);
    }

    public function test_a_claim_that_checks_nothing_fails_even_when_not_recording(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('made no assertions, so it proved nothing');

        $configuration = $this->startBrowser();
        new Browser($this->driver ?? self::fail('Driver did not start.'), $configuration)->prove('All is well', fn (): bool => true);
    }

    public function test_a_gesture_outside_a_beat_is_not_measured(): void
    {
        $browser = $this->recordingBrowser('/recording.html');

        $browser->select('Colour', 'Blue');

        self::assertCount(1, $this->finished($browser)->moments);
    }

    /**
     * @param  list<Moment>  $moments
     * @return list<string|null>
     */
    private function gestures(array $moments): array
    {
        return array_values(array_map(
            static fn (Moment $moment): ?string => $moment->action,
            array_filter($moments, static fn (Moment $moment): bool => $moment->overlay !== null),
        ));
    }

    /**
     * On a slow machine a wait can last long enough to earn a frame of its own.
     *
     * @return list<Moment>
     */
    private function withoutWaits(TestRecording $recording): array
    {
        return array_values(array_filter($recording->moments, static fn (Moment $moment): bool => ! $moment->waiting));
    }

    private function recordingBrowser(string $path): Browser
    {
        $configuration = $this->startBrowser(timeout: 2000);
        $this->driver->navigate($configuration->baseUrl.$path);

        return new Browser($this->driver ?? self::fail('Driver did not start.'), $configuration)->recording();
    }

    private function finished(Browser $browser): TestRecording
    {
        return $browser->finishedRecording('BrowserRecordingTest::test', true, null, 'A recording')
            ?? self::fail('Expected a recording.');
    }

    /**
     * @return list<string>
     */
    private function distinctImages(Browser $browser): array
    {
        return array_values(array_unique(array_map(
            static fn (Moment $moment): string => md5($moment->screenshot),
            $this->finished($browser)->moments,
        )));
    }

    private function startBrowser(int $timeout = 200): Configuration
    {
        $server = $this->server ?? self::fail('Static-site server did not start.');

        $this->driver = new FirefoxBiDiDriver(new LaunchOptions(headless: true));
        $this->driver->start();
        $this->driver->navigate($server->baseUrl.'/index.html');

        return new Configuration(
            baseUrl: $server->baseUrl,
            timeouts: new Timeouts(default: $timeout, navigation: 5000, assertion: $timeout),
        );
    }

    private static function deleteTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        foreach ((array) scandir($path) as $entry) {
            if (! is_string($entry)) {
                continue;
            }
            if ($entry === '.') {
                continue;
            }
            if ($entry === '..') {
                continue;
            }
            $full = "{$path}/{$entry}";
            is_dir($full) ? self::deleteTree($full) : @unlink($full);
        }
        @rmdir($path);
    }
}
