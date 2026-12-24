<?php

declare(strict_types=1);

namespace Vusys\Tetryon\PHPUnit\Report;

use Vusys\Tetryon\Core\Selector\ElementNotFoundException;

/**
 * One captured moment in a recorded test: a screenshot plus everything
 * {@see ReportRenderer} needs to place it on the timeline and caption it.
 *
 * @see RecordingSession::runBeat(), ::sample(), ::captureAssertion(), ::finish() —
 * the calls that produce a Moment.
 */
final readonly class Moment
{
    /**
     * @param  string  $screenshot  the frame: a {@see FrameSpool} path when recorded, or image bytes
     * @param  string  $caption  what this moment shows
     * @param  int  $stepIndex  the beat this moment belongs to; 0 for a moment before the first beat
     * @param  float  $progress  timeline position in whole-beat units (2.6 means beat 3 is 60% done)
     * @param  int  $durationMs  how long the beat this moment closes took; 0 on any other moment
     * @param  'passed'|'failed'|null  $outcome  set only on a closing or failing moment
     * @param  bool  $verified  set on an assertion's proof moment
     * @param  ElementNotFoundException|null  $selectorFailure  set when this moment's action failed to resolve a target
     * @param  list<string>  $assertions  the Browser assertion calls this moment proved, e.g. `assertSee("1 item left")`
     * @param  int  $atMs  when this moment was captured, in ms since recording began — playback paces itself on the gaps
     * @param  array<string, mixed>|null  $overlay  what to mark out on this frame: the viewport rect a gesture is about to act on, or a `proof`'s rect, `note`, or `claim` and `code`
     *                                              (`x`,`y`,`w`,`h` within `vw`×`vh`) and, for a `<select>`, its `options` and `selected` label
     * @param  bool  $key  a moment the story is told in (a beat's edges, a gesture, a proof, a failure), taken of a page at rest;
     *                     false for an in-between frame sampled while waiting or settling, which only Play shows
     * @param  string|null  $step  the label of the beat this moment belongs to; null before the first
     * @param  string|null  $action  what the test is doing in this frame, such as a gesture, a wait or a proof
     * @param  bool  $waiting  whether that action is a wait
     * @param  string|null  $actor  who is at the browser, when the test has said
     */
    public function __construct(
        public string $screenshot,
        public string $caption,
        public int $stepIndex,
        public float $progress,
        public int $durationMs,
        public ?string $outcome = null,
        public bool $verified = false,
        public ?ElementNotFoundException $selectorFailure = null,
        public array $assertions = [],
        public int $atMs = 0,
        public ?array $overlay = null,
        public bool $key = true,
        public ?string $step = null,
        public ?string $action = null,
        public bool $waiting = false,
        public ?string $actor = null,
    ) {}
}
