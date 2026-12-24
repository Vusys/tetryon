<?php

declare(strict_types=1);

namespace Vusys\Tetryon\PHPUnit\Report;

use Throwable;
use Vusys\Tetryon\Core\Diagnostics\ArtifactBag;
use Vusys\Tetryon\Core\Selector\ElementNotFoundException;
use Vusys\Tetryon\Firefox\FirefoxBiDiDriver;
use Vusys\Tetryon\PHPUnit\Browser;

/**
 * The recording collaborator every {@see Browser} holds — inert until
 * {@see Browser::recording()} activates it, so a test that never opts in
 * pays no screenshot cost and sees no behaviour change (issue #102).
 *
 * Once active, {@see Browser::beat()} is the single marker verb: it
 * captures a "before" moment, runs its body, then captures a timed "after"
 * moment — replacing the old `note()`/`step()`/`type()` split with one
 * container. Assertions caption themselves via {@see captureAssertion()},
 * called from every `Browser::assertX()` method — no verb, no label.
 */
final class RecordingSession
{
    private bool $active = false;

    private ?string $title = null;

    private int $beatIndex = 0;

    private ?string $currentLabel = null;

    /** The label of the last beat opened, which outlives it: a proof after a beat belongs to it. */
    private ?string $stepLabel = null;

    private ?string $action = null;

    private ?string $actor = null;

    private bool $waiting = false;

    private float $waitingSince = 0.0;

    /** @var list<Moment> */
    private array $moments = [];

    private float $startedAt = 0.0;

    /** md5 of the last raw screenshot, and the spooled frame it became. */
    private ?string $lastHash = null;

    private string $lastImage = '';

    /** How long a wait on an unchanging page goes on before it's worth a frame of its own. */
    private const int NOTABLE_WAIT_MS = 300;

    private const int SETTLE_INTERVAL_MS = 100;

    private const int SETTLE_CAP_MS = 500;

    private const int LOAD_CAP_MS = 2000;

    /** Resolves with location.href once loaded, fonts ready and two frames painted — or after %d ms regardless. */
    private const string LOADED_SCRIPT = <<<'JS'
        new Promise((done) => {
            setTimeout(() => done(location.href), %d);
            const painted = () => document.fonts.ready.then(() => requestAnimationFrame(() => requestAnimationFrame(() => done(location.href))));
            if (document.readyState === 'complete') { painted(); } else { addEventListener('load', painted, { once: true }); }
        })
        JS;

    public function __construct(private readonly FirefoxBiDiDriver $driver) {}

    public function activate(?string $title = null): void
    {
        if (! $this->active) {
            $this->startedAt = microtime(true);
        }
        $this->active = true;
        $this->title = $title;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Run $body with nothing photographed — setup the story shouldn't show,
     * like the testing-only login route. Recording resumes after, as it was.
     *
     * @param  callable(): mixed  $body
     */
    public function paused(callable $body): void
    {
        $active = $this->active;
        $this->active = false;

        try {
            $body();
        } finally {
            $this->active = $active;
        }
    }

    /**
     * Run $body as a labelled beat: capture a "before" moment, invoke
     * $body, then capture a timed "after" moment — unless $body's own
     * failure already captured one (see {@see captureFailure()}), in which
     * case the exception it threw is still propagating and this method
     * never reaches its closing capture at all. $body always runs, active
     * or not — recording only ever changes whether the beat is
     * photographed, never whether it happens.
     *
     * A beat opened inside another runs its body as part of the outer one:
     * the outer label is the step, and the inner label is dropped. So a
     * helper can label its own work and still be called from inside a
     * caller's beat.
     *
     * @param  callable(): mixed  $body
     */
    public function runBeat(string $label, callable $body): void
    {
        if (! $this->active || $this->currentLabel !== null) {
            $body();

            return;
        }

        $this->beatIndex++;
        $this->currentLabel = $this->stepLabel = $label;
        $this->doing(null);
        $startedAt = microtime(true);
        $this->capture($label, $this->beatIndex, $this->beatIndex - 1, 0);

        $body();

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $this->capture($label, $this->beatIndex, $this->beatIndex, $durationMs, settle: true);
        $this->currentLabel = null;
    }

    /** Say who is at the browser, for every frame from here until someone else is. */
    public function actor(string $person): void
    {
        $this->actor = $person;
    }

    /** Say what the test is doing, captioning every frame from here until it does something else. */
    public function doing(?string $action): void
    {
        $this->action = $action === null ? null : $this->readable($action);
        $this->waiting = false;
    }

    /** As {@see doing()}, for a wait: the report shows it as one, and for how long. */
    public function waiting(string $for): void
    {
        $this->doing($for);
        $this->waiting = true;
        $this->waitingSince = microtime(true);
    }

    /** UUIDs cut to their first block and long text cut short, so a caption can be read at a glance. */
    private function readable(string $text): string
    {
        $text = (string) preg_replace('/\b([0-9a-f]{8})(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b/i', '$1…', $text);

        return mb_strlen($text) > 160 ? mb_substr($text, 0, 159).'…' : $text;
    }

    /**
     * A frame of whatever the page looks like right now, kept only if it
     * differs from the last one captured. Called on every failed poll of a
     * `Browser` wait, so a slow step (a form submitting, a page navigating)
     * shows up as the frames it actually went through rather than one still
     * held for its whole duration. Only inside a beat — outside one there is
     * no label to file the frame under. Never throws.
     *
     * @param  array<string, mixed>|null  $overlay  see {@see Moment::$overlay}; a frame carrying one is always kept
     */
    public function sample(?array $overlay = null): void
    {
        if (! $this->active || $this->currentLabel === null) {
            return;
        }

        $this->frame($this->currentLabel, $overlay);
    }

    /**
     * Shoot and append a frame unless it repeats the last one. A gesture
     * frame is a key moment; anything else is an in-between frame.
     *
     * @param  array<string, mixed>|null  $overlay
     */
    private function frame(string $caption, ?array $overlay = null): void
    {
        $previous = $this->lastHash;
        try {
            $image = $this->shoot();
        } catch (Throwable) {
            return;
        }

        $last = $this->moments === [] ? null : $this->moments[count($this->moments) - 1];
        $unchanged = $this->lastHash === $previous;

        // Nothing new to show: the same picture, and either no gesture or
        // the very gesture the last frame already marked out (a verb that
        // probes its target twice). A long wait is news even on a still page.
        $notableWait = $this->waiting && $last?->action !== $this->action
            && (microtime(true) - $this->waitingSince) * 1000 >= self::NOTABLE_WAIT_MS;
        if ($unchanged && ! $notableWait && ($overlay === null || $last?->overlay === $overlay)) {
            return;
        }

        $this->moments[] = new Moment(
            screenshot: $image,
            caption: $caption,
            stepIndex: $this->beatIndex,
            progress: max(0, $this->beatIndex - 1),
            durationMs: 0,
            atMs: $this->elapsedMs(),
            overlay: $overlay,
            key: $overlay !== null,
            step: $this->stepLabel,
            action: $this->action,
            waiting: $this->waiting,
            actor: $this->actor,
        );
    }

    /**
     * Whether a gesture happening right now would be photographed — lets
     * `Browser` skip measuring the target when nothing would use it.
     */
    public function isInBeat(): bool
    {
        return $this->active && $this->currentLabel !== null;
    }

    /**
     * Keep sampling after a beat's body returns until the page stops
     * changing, so the closing frame isn't taken mid-transition (a modal
     * still fading in). Pixel-based and bounded: a page that never stops
     * moving costs the cap, not a wait timeout.
     *
     * ponytail: a change that starts more than one interval after the body
     * returns is still missed; end the body with a visual assertion for those.
     */
    private function settle(string $caption): void
    {
        $deadline = microtime(true) + self::SETTLE_CAP_MS / 1000;
        $this->frame($caption);

        do {
            usleep(self::SETTLE_INTERVAL_MS * 1000);
            $count = count($this->moments);
            $this->frame($caption);
        } while (count($this->moments) > $count && microtime(true) < $deadline);
    }

    /**
     * Wait (bounded) for the page to finish loading — images, stylesheets,
     * web fonts — and paint, then return its URL. A proof taken the instant
     * a URL changes otherwise shows a page with its background still missing.
     * Null when the page can't be asked, e.g. mid-navigation.
     */
    private function loadedUrl(): ?string
    {
        try {
            $url = $this->driver->evaluateScript(sprintf(self::LOADED_SCRIPT, self::LOAD_CAP_MS));
        } catch (Throwable) {
            return null;
        }

        return is_string($url) ? $url : null;
    }

    /**
     * A self-captioned proof moment for an assertion that just passed —
     * doesn't advance the beat counter, since it belongs to whichever beat
     * is currently open. $caption replaces the exact call as the moment's
     * caption; the call stays in its assertions list either way. $mark says
     * what to mark out in the frame, asked for once the page has settled.
     *
     * @param  (callable(): (array<string, mixed>|null))|null  $mark
     */
    public function captureAssertion(string $description, ?string $caption = null, ?callable $mark = null): void
    {
        $this->doing(null);
        if (! $this->active) {
            return;
        }

        $caption = $this->readable($caption ?? $description);
        $this->doing($caption);
        $this->capture($caption, $this->beatIndex, $this->beatIndex, 0, verified: true, assertions: [$description], settle: true, mark: $mark);
        $this->doing(null);
    }

    /**
     * Captures the moment a gesture or assertion failed — guarded, since a
     * driver that just threw may be in a bad state. Carries the
     * selector-resolution trace when the failure was an
     * {@see ElementNotFoundException}, since that's only available here, not
     * at teardown time. $caption defaults to what was being done
     * (a gesture failure); an assertion passes what it expected, with its
     * exact call as $assertion, so the report names what actually failed.
     * $overlay is as {@see Moment::$overlay}.
     *
     * The exception this is called for is always rethrown by the caller
     * afterwards, which is what stops {@see runBeat()} from also appending
     * a neutral "after" moment for the same beat — this failure moment is
     * that beat's closing evidence.
     *
     * @param  array<string, mixed>|null  $overlay
     */
    public function captureFailure(Throwable $exception, ?string $caption = null, ?string $assertion = null, ?array $overlay = null): void
    {
        if (! $this->active) {
            return;
        }

        try {
            $screenshot = $this->shoot();
        } catch (Throwable) {
            return;
        }

        $this->moments[] = new Moment(
            screenshot: $screenshot,
            caption: $this->readable($caption ?? $this->action ?? $this->currentLabel ?? 'Failed'),
            stepIndex: $this->beatIndex,
            progress: max(0, $this->beatIndex - 1),
            durationMs: 0,
            outcome: 'failed',
            selectorFailure: $exception instanceof ElementNotFoundException ? $exception : null,
            assertions: $assertion === null ? [] : [$assertion],
            atMs: $this->elapsedMs(),
            overlay: $overlay,
            step: $this->stepLabel,
            action: $this->action,
            actor: $this->actor,
        );
    }

    /**
     * Append the closing pass/fail moment and return this test's recording.
     * $fallbackTitle is used only when {@see Browser::recording()} was
     * called without an explicit title.
     */
    public function finish(string $testId, bool $passed, ?ArtifactBag $diagnostics, string $fallbackTitle): TestRecording
    {
        $this->doing(null);
        $this->capture(
            $passed ? 'Passed' : 'Failed',
            $this->beatIndex,
            $this->beatIndex,
            0,
            outcome: $passed ? 'passed' : 'failed',
            settle: true,
        );

        return new TestRecording(
            testId: $testId,
            title: $this->title ?? $fallbackTitle,
            passed: $passed,
            moments: $this->moments,
            diagnostics: $diagnostics,
        );
    }

    /**
     * @param  'passed'|'failed'|null  $outcome
     * @param  list<string>  $assertions
     * @param  (callable(): (array<string, mixed>|null))|null  $mark
     */
    private function capture(
        string $caption,
        int $stepIndex,
        int $progress,
        int $durationMs,
        bool $verified = false,
        ?string $outcome = null,
        array $assertions = [],
        bool $settle = false,
        ?callable $mark = null,
    ): void {
        // A test's first beat opens before anything has been visited.
        if ($this->loadedUrl() === 'about:blank') {
            return;
        }

        if ($settle) {
            $this->settle($this->currentLabel ?? $caption);
        }

        // Firefox refuses a screenshot mid-navigation; recording must never fail the test.
        try {
            $screenshot = $this->shoot();
        } catch (Throwable) {
            return;
        }

        try {
            $overlay = $mark === null ? null : $mark();
        } catch (Throwable) {
            $overlay = null;
        }

        // The key moment supersedes an in-between frame of the same picture just before it.
        $last = $this->moments === [] ? null : $this->moments[count($this->moments) - 1];
        if ($last instanceof Moment && ! $last->key && ! $last->waiting && $last->screenshot === $screenshot) {
            array_pop($this->moments);
        }

        $this->moments[] = new Moment(
            screenshot: $screenshot,
            caption: $caption,
            stepIndex: $stepIndex,
            progress: max(0, $progress),
            durationMs: $durationMs,
            outcome: $outcome,
            verified: $verified,
            assertions: $assertions,
            atMs: $this->elapsedMs(),
            overlay: $overlay,
            step: $this->stepLabel,
            actor: $this->actor,
        );
    }

    /**
     * Screenshot the page and return its frame — a path in the
     * {@see FrameSpool}, encoded in the background. An unchanged page returns
     * the very same path as last time, so identical frames cost nothing.
     */
    private function shoot(): string
    {
        $png = $this->driver->screenshot();
        $hash = md5($png);

        if ($hash !== $this->lastHash) {
            $this->lastHash = $hash;
            $this->lastImage = FrameSpool::shared()->put($png);
        }

        return $this->lastImage;
    }

    private function elapsedMs(): int
    {
        return (int) round((microtime(true) - $this->startedAt) * 1000);
    }
}
