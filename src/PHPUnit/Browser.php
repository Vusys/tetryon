<?php

declare(strict_types=1);

namespace Vusys\Tetryon\PHPUnit;

use PHPUnit\Framework\Assert;
use Throwable;
use Vusys\Tetryon\Core\Config\Configuration;
use Vusys\Tetryon\Core\Diagnostics\ArtifactBag;
use Vusys\Tetryon\Core\Dialog\DialogExpectation;
use Vusys\Tetryon\Core\Dialog\UnhandledDialogException;
use Vusys\Tetryon\Core\NaturalLanguage\StepParser;
use Vusys\Tetryon\Core\NaturalLanguage\UnknownStepException;
use Vusys\Tetryon\Core\Selector\ElementInfo;
use Vusys\Tetryon\Core\Selector\ElementNotFoundException;
use Vusys\Tetryon\Core\Selector\ElementReference;
use Vusys\Tetryon\Core\Selector\OptionNotFoundException;
use Vusys\Tetryon\Core\Selector\SelectorResolver;
use Vusys\Tetryon\Core\Selector\SelectorStrategy;
use Vusys\Tetryon\Core\Selector\UndrivableElementException;
use Vusys\Tetryon\Core\Support\AssertionLog;
use Vusys\Tetryon\Core\Support\TimeoutException;
use Vusys\Tetryon\Core\Support\Waiter;
use Vusys\Tetryon\Firefox\Bidi\BiDiTrace;
use Vusys\Tetryon\Firefox\FirefoxBiDiDriver;
use Vusys\Tetryon\Firefox\NetworkRecord;
use Vusys\Tetryon\PHPUnit\Report\ClosureSource;
use Vusys\Tetryon\PHPUnit\Report\RecordingSession;
use Vusys\Tetryon\PHPUnit\Report\SuiteReport;
use Vusys\Tetryon\PHPUnit\Report\TestRecording;

/**
 * The fluent, user-facing browser API. Wraps the Firefox driver and turns its
 * primitives into the readable verbs and assertions a PHPUnit test calls.
 *
 * Auto-waiting is the contract: every action waits for its target to be
 * actionable, and every assertion retries until it passes or the timeout
 * elapses — so tests never need a manual `sleep()`. Assertions delegate to
 * PHPUnit so failures appear as normal test failures.
 */
final readonly class Browser
{
    /** How an action resolves its target: any match, an interactive one, or a button. */
    private const string RESOLVE_ANY = 'any';

    private const string RESOLVE_INTERACTIVE = 'interactive';

    private const string RESOLVE_PRESSABLE = 'pressable';

    /** Inputs whose value is chosen from a widget rather than typed. */
    private const array PICKER_INPUT_TYPES = ['date', 'datetime-local', 'month', 'week', 'time', 'color', 'range'];

    /** A target written as a selector (CSS, XPath, @test-id) rather than a name. */
    private const string SELECTOR_PATTERN = '~^(\\[|//|\\(|@|#|\\.)|[\\[\\]=>]~';

    private const string NAME_SCRIPT = 'function(){ const clean = (s) => (s || "").replace(/\\s+/g, " ").trim();'
        .' const field = ["input", "select", "textarea"].includes(this.tagName.toLowerCase());'
        .' const name = clean(this.getAttribute("aria-label")) || clean(this.labels && this.labels[0] ? this.labels[0].innerText : "")'
        .' || clean(this.getAttribute("placeholder")) || clean(this.getAttribute("title"))'
        .' || (field ? "" : clean(this.innerText)) || (["checkbox", "radio"].includes(this.type) ? clean(this.value) : "") || clean(this.getAttribute("name"));'
        .' return name.length > 40 ? name.slice(0, 39) + "…" : name; }';

    /**
     * Where a proof is on the page, for the report to mark out. `seen` is false
     * when the box is scrolled away, clipped, or covered by something else,
     * judged at the middle of the part inside the viewport.
     */
    private const string BOX_SCRIPT = 'const box = (b, el) => { const middle = (from, to, size) => (Math.max(from, 0) + Math.min(to, size)) / 2;'
        .' const inside = b.right > 0 && b.bottom > 0 && b.x < innerWidth && b.y < innerHeight;'
        .' const hit = inside && el.getRootNode().elementFromPoint(middle(b.x, b.right, innerWidth), middle(b.y, b.bottom, innerHeight));'
        .' return { x: b.x, y: b.y, w: b.width, h: b.height, vw: innerWidth, vh: innerHeight,'
        .' seen: !!hit && (el.contains(hit) || hit.contains(el)) }; };';

    /** The element itself, or its label when a styled control hides the real one. */
    private const string ELEMENT_BOX_SCRIPT = 'function(){ '.self::BOX_SCRIPT
        .' const el = [this, ...(this.labels || [])].find((e) => e.getBoundingClientRect().width > 0 && getComputedStyle(e).opacity !== "0");'
        .' return el ? JSON.stringify(box(el.getBoundingClientRect(), el)) : null; }';

    /**
     * The first occurrence of $text that can be seen, or failing that the
     * first there is. Goes down only into elements whose text has it, to the
     * smallest one, then to the words themselves when one text node has them all.
     */
    private const string TEXT_BOX_BODY = self::BOX_SCRIPT
        .' const words = (el) => { const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT); let node;'
        .'  while (node = walker.nextNode()) { const at = node.data.toLowerCase().indexOf(text.toLowerCase());'
        .'   if (at !== -1 && at + text.length <= node.length) { const range = document.createRange();'
        .'    range.setStart(node, at); range.setEnd(node, at + text.length); return range.getBoundingClientRect(); } }'
        .'  return el.getBoundingClientRect(); };'
        .' let first = null;'
        .' const search = (el) => { if (!(el.innerText || "").includes(text) || !el.checkVisibility({ visibilityProperty: true })) return null;'
        .'  let inside = false; for (const child of el.children) { const found = search(child); if (found && found.seen) return found; inside = inside || !!found; }'
        .'  if (inside) return first; const found = box(words(el), el); first = first || found; return found; };'
        .' const roots = [r]; for (const root of roots) {'
        .'  for (const el of root === r ? [r] : root.children) { const found = search(el); if (found && found.seen) return JSON.stringify(found); }'
        .'  for (const el of root.querySelectorAll("*")) { if (el.shadowRoot) roots.push(el.shadowRoot); } }'
        .' return first ? JSON.stringify(first) : null;';

    private const string SET_PICKER_VALUE_SCRIPT = 'function(value){ this.value = value;'
        .' this.dispatchEvent(new Event("input", { bubbles: true }));'
        .' this.dispatchEvent(new Event("change", { bubbles: true })); return this.value; }';

    /**
     * Injected actionability probe. Rejects invisible / transparent /
     * pointer-event-deaf elements, waits for the bounding box to be stable
     * across one animation frame (covering transform and size transitions, not
     * just opacity), then hit-tests the click point so an overlay painted on top
     * makes the action wait rather than land on the wrong element. Returns `ok`
     * or a short failure reason.
     *
     * Scrolling is deliberately reluctant, and happens at two points:
     *
     * 1. Before probing, when the target is not fully in view — measured against
     *    the viewport *and* the visible box of every scrollable ancestor, so an
     *    element scrolled out of an `overflow: auto` pane (a scrollable modal
     *    body, a sticky-footer panel) counts as out of view even though its
     *    layout position is still on-screen (issue #117).
     * 2. After the hit test fails, as a recovery — a `position: fixed` bar can
     *    cover a target that is inside the viewport and inside every pane, and
     *    centring is exactly what clears it. Deciding to scroll before anything
     *    is known about occlusion is what made both shapes of #117 unfixable.
     *
     * A target that is already clear is therefore never moved, so the scroll
     * can't reposition or dismiss a scroll-sensitive overlay (popover / tooltip
     * / menu) out from under the click (issue #96). When a scroll does run it is
     * instant (`behavior: instant` overrides any `scroll-behavior: smooth` —
     * Bootstrap Reboot sets it on :root — so the scroll can't animate under the
     * click), centred vertically (`block: center`, to clear fixed/sticky top and
     * bottom bars) but only as far as needed horizontally (`inline: nearest`).
     */
    private const string ACTIONABLE_JS = <<<'JS'
        async function () {
          const self = this;
          const clips = function (el) {
            if (el === document.body || el === document.documentElement) return false;
            const s = getComputedStyle(el);
            if (!/^(auto|scroll|hidden|clip)$/.test(s.overflowY) && !/^(auto|scroll|hidden|clip)$/.test(s.overflowX)) return false;
            return el.scrollHeight > el.clientHeight || el.scrollWidth > el.clientWidth;
          };
          const inView = function () {
            const r = self.getBoundingClientRect();
            const vw = window.innerWidth || document.documentElement.clientWidth;
            const vh = window.innerHeight || document.documentElement.clientHeight;
            if (r.top < 0 || r.left < 0 || r.bottom > vh || r.right > vw) return false;
            for (let p = self.parentElement; p; p = p.parentElement) {
              if (!clips(p)) continue;
              const q = p.getBoundingClientRect();
              if (r.top < q.top || r.left < q.left || r.bottom > q.bottom || r.right > q.right) return false;
            }
            return true;
          };
          const centre = function () {
            self.scrollIntoView({ behavior: 'instant', block: 'center', inline: 'nearest' });
          };
          const lands = function (hit) {
            return !!hit && (hit === self || self.contains(hit) || hit.contains(self));
          };
          const topmost = function (r) {
            const x = r.left + r.width / 2, y = r.top + r.height / 2;
            let el = document.elementFromPoint(x, y);
            // elementFromPoint returns the shadow host, not the element inside it,
            // and Node.contains() doesn't cross shadow boundaries — so descend
            // open shadow roots to the deepest element at the point (#151).
            while (el && el.shadowRoot) {
              const inner = el.shadowRoot.elementFromPoint(x, y);
              if (!inner || inner === el) break;
              el = inner;
            }
            return el;
          };

          const s = getComputedStyle(this);
          if (this.disabled) return 'disabled';
          if (s.display === 'none' || s.visibility === 'hidden') return 'hidden';
          if (parseFloat(s.opacity) === 0) return 'transparent';
          if (s.pointerEvents === 'none') return 'no-pointer-events';
          if (!inView()) centre();
          const a = this.getBoundingClientRect();
          if (!(a.width || a.height)) return 'zero-size';
          let b = await new Promise(res => requestAnimationFrame(() => res(this.getBoundingClientRect())));
          if (a.x !== b.x || a.y !== b.y || a.width !== b.width || a.height !== b.height) return 'unstable';
          let hit = topmost(b);
          if (!lands(hit)) {
            centre();
            b = this.getBoundingClientRect();
            hit = topmost(b);
          }
          if (!hit) return 'off-screen';
          if (lands(hit)) return 'ok';
          if (hit.id) return 'occluded:#' + hit.id;
          if (typeof hit.className === 'string' && hit.className.trim()) {
            return 'occluded:.' + hit.className.trim().split(/\s+/).join('.');
          }
          return 'occluded:' + hit.tagName.toLowerCase();
        }
        JS;

    /**
     * The body of {@see blur()}, operating on a local `el`. Fires the real blur,
     * and only if the browser didn't dispatch one (headless Firefox never does)
     * synthesises `blur` + bubbling `focusout` so commit-on-blur handlers run
     * exactly once in both headless and headed modes.
     */
    private const string BLUR_BODY = <<<'JS'
        if (el && el !== document.body) {
          let fired = false;
          const mark = function () { fired = true; };
          el.addEventListener('blur', mark, { once: true, capture: true });
          el.blur();
          el.removeEventListener('blur', mark, { capture: true });
          if (!fired) {
            el.dispatchEvent(new FocusEvent('blur'));
            el.dispatchEvent(new FocusEvent('focusout', { bubbles: true }));
          }
        }
        JS;

    /**
     * The body of {@see visibleText()}, operating on a root `r` (document.body or
     * the scoped element). `innerText` for the light DOM, plus the text content of
     * every open shadow root beneath it so shadow-DOM apps aren't invisible (#151).
     */
    private const string VISIBLE_TEXT_BODY = <<<'JS'
        if (!r) return '';
        let text = r.innerText || '';
        const collect = function (node) {
          node.querySelectorAll('*').forEach(function (el) {
            if (el.shadowRoot) {
              text += '\n' + (el.shadowRoot.textContent || '');
              collect(el.shadowRoot);
            }
          });
        };
        collect(r);
        if (r.shadowRoot) text += '\n' + (r.shadowRoot.textContent || '');
        return text;
        JS;

    private SelectorResolver $resolver;

    private AssertionLog $assertionLog;

    private RecordingSession $recording;

    public function __construct(
        private FirefoxBiDiDriver $driver,
        private Configuration $configuration,
        ?SelectorResolver $resolver = null,
        private ?ElementReference $scope = null,
        ?RecordingSession $recording = null,
    ) {
        $this->resolver = $resolver ?? new SelectorResolver(
            $driver,
            new SelectorStrategy,
            $configuration->selectorTestAttributes,
        );
        $this->assertionLog = new AssertionLog;
        $this->recording = $recording ?? new RecordingSession($driver);
    }

    private function describeValue(mixed $value): string
    {
        return is_string($value) ? "\"{$value}\"" : (string) json_encode($value);
    }

    // ── Recording ────────────────────────────────────────────────────────

    /**
     * Turn on the browsable-report recording for this test (issue #102).
     * Every {@see beat()} and passing assertion captures a screenshot from
     * here on; a test that never calls this pays no screenshot cost and
     * behaves exactly as before.
     *
     * $title is what the report shows for this test — usually worth writing
     * by hand, since a good title is a sentence a teammate can skim. Left
     * unset, it falls back to PHPUnit's own derived test name.
     */
    public function recording(?string $title = null): self
    {
        $this->recording->activate($title);

        return $this;
    }

    /** Whether {@see recording()} (or a #[Record] attribute) turned recording on. */
    public function isRecording(): bool
    {
        return $this->recording->isActive();
    }

    /**
     * Run $body without photographing anything — setup that isn't part of
     * the story. It still runs exactly as normal; recording resumes after.
     *
     * @param  callable(self): mixed  $body
     */
    public function unrecorded(callable $body): self
    {
        $this->recording->paused(fn (): mixed => $body($this));

        return $this;
    }

    /**
     * Run $body as a labelled beat of the recording — the one verb that
     * replaces the old note()/step()/type()/assert() split. Captures a
     * "before" moment, invokes $body with this browser, then captures a
     * timed "after" moment; grouping several gestures under one beat is an
     * editorial choice, not something this counts for you. $body always
     * runs — recording only ever changes whether it's photographed, never
     * whether it happens.
     *
     * The closure is the point: a gesture has to be inside some beat's body
     * to be captured at all, rather than "belongs to whatever beat is
     * chained before it" being a rule you hold in your head. It also folds
     * away the old separate escape hatch for a non-browser wait — that's
     * just a beat whose body doesn't happen to call a `Browser` method:
     *
     *     $this->browser()->recording()
     *         ->beat('Answer the question', fn ($b) => $b->click('Yes'))
     *         ->beat('Persist', fn () => $this->waitForAnswersPersisted($record, 1))
     *         ->beat('Submit', fn ($b) => $b->click('Submit'));
     *
     * @param  callable(self): mixed  $body
     */
    public function beat(string $label, callable $body): self
    {
        $this->recording->runBeat($label, fn (): mixed => $body($this));

        return $this;
    }

    /**
     * Say who is at the browser from here on, for a story told by several
     * people: the report names them on each step, in a colour of their own.
     * It is a label only; signing them in is still the test's job.
     */
    public function as(string $person): self
    {
        $this->recording->actor($person);

        return $this;
    }

    /**
     * Prove something the page can't show, such as what was saved, in front
     * of whoever watches the recording. $checks makes ordinary PHPUnit
     * assertions; the player shows $claim over the dimmed page. Hovering over
     * it in the outline gives the code of $checks, so what was said can be
     * held against what was checked.
     *
     *     ->prove('The order is saved as paid', fn () => self::assertSame('paid', $order->fresh()->status))
     *
     * Runs whether or not the test is recording, and fails if $checks
     * asserts nothing: a claim alone proves nothing.
     *
     * @param  callable(self): mixed  $checks
     */
    public function prove(string $claim, callable $checks): self
    {
        $code = $this->recording->isActive() ? ClosureSource::of($checks) : null;
        $card = ['proof' => true, 'claim' => $claim];
        $before = Assert::getCount();

        try {
            $checks($this);
            $made = Assert::getCount() - $before;
            if ($made === 0) {
                Assert::fail("prove(\"{$claim}\") made no assertions, so it proved nothing.");
            }
        } catch (Throwable $e) {
            $this->recording->captureFailure($e, "Expected: {$claim}", $code ?? $claim, [...$card, 'failure' => $e->getMessage()]);

            throw $e;
        }

        $this->assertionLog->record("prove(\"{$claim}\")");
        $this->recording->captureAssertion($code ?? $claim, $claim, static fn (): array => [...$card, 'checks' => $made]);

        return $this;
    }

    /**
     * Wait for $holds, then run the PHPUnit assertion, capturing its outcome
     * into the recording either way: a failure moment captioned with what was
     * expected if it throws (rethrown afterwards), or a self-captioned proof moment if it
     * passes. Every assertX() method funnels through this so a failure is
     * never the one moment the report has nothing to show for.
     *
     * $phrase is the proof in plain English, with `{name}` standing for the
     * element $target resolves to: `{name} is "1"` becomes `“Minimum” is "1"`.
     * $label replaces it outright. The exact $call still heads the moment's
     * assertions list.
     *
     * $mark says what the report marks out as the proof; without one it is the
     * element $target resolves to. Called only while recording.
     *
     * @param  (callable(): bool)|null  $holds  null to assert at once, without waiting
     * @param  callable(): mixed  $assert
     * @param  (callable(): (array<string, mixed>|null))|null  $mark
     */
    private function verify(?callable $holds, callable $assert, string $call, string $phrase, ?string $target = null, ?string $label = null, ?callable $mark = null): void
    {
        if ($holds !== null) {
            $waitingFor = strtr($phrase, ['{name}' => $this->quoteName($target ?? '')]);
            $this->recording->waiting($label === null ? 'Waiting until '.lcfirst($waitingFor) : "Waiting for: {$label}");
            $this->wait($this->configuration->timeouts->assertion, $holds);
        }

        try {
            $assert();
        } catch (Throwable $e) {
            $this->recording->captureFailure($e, 'Expected: '.($label ?? strtr($phrase, ['{name}' => $this->quoteName($target ?? '')])), $call);

            throw $e;
        }

        $this->assertionLog->record($call);
        $this->recording->captureAssertion($call, $label ?? strtr($phrase, [
            '{name}' => $target === null ? '' : $this->quoteName($this->nameOf($target) ?? $target),
        ]), $mark ?? ($target === null ? null : fn (): ?array => $this->elementMark($target)));
    }

    /** @return array<string, mixed>|null */
    private function elementMark(string $target): ?array
    {
        $element = $this->resolveNow($target);

        return $element instanceof ElementReference
            ? $this->boxMark($this->driver->callFunctionOn($element, self::ELEMENT_BOX_SCRIPT))
            : null;
    }

    /** @return array<string, mixed>|null */
    private function textMark(string $text): ?array
    {
        return $this->boxMark($this->scope instanceof ElementReference
            ? $this->driver->callFunctionOn($this->scope, 'function(text){ const r = this; '.self::TEXT_BOX_BODY.' }', $text)
            : $this->driver->evaluateScript('(function(text){ const r = document.body; '.self::TEXT_BOX_BODY.' })('.json_encode($text, JSON_THROW_ON_ERROR).')'));
    }

    /**
     * A measured box as a mark, or a note when a screenshot can't show it.
     *
     * @return array<string, mixed>|null
     */
    private function boxMark(mixed $json): ?array
    {
        $box = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($box)) {
            return null;
        }

        /** @var array<string, mixed> $box */
        return $box['seen'] === true ? ['proof' => true, ...$box] : $this->noteMark('On the page, outside this view');
    }

    /**
     * For a proof with no place on the page: its address, or what isn't there.
     *
     * @return array{proof: true, note: string}
     */
    private function noteMark(string $note): array
    {
        return ['proof' => true, 'note' => $note];
    }

    private function quoteName(string $name): string
    {
        // A test id reads as words: `@save-button` → “save button”.
        if (preg_match('/^@[\w-]+$/', $name) === 1) {
            $name = strtr(substr($name, 1), '-_', '  ');
        }

        return "“{$name}”";
    }

    /**
     * What a person would call the element $target resolves to — its
     * aria-label, label, placeholder, title or short text — when $target is
     * a selector rather than such a name already, and only while recording
     * (it costs a round trip). Null when there's nothing better to say.
     */
    private function nameOf(string $target): ?string
    {
        if (! $this->recording->isActive() || preg_match(self::SELECTOR_PATTERN, $target) !== 1) {
            return null;
        }

        $element = $this->resolveNow($target);
        if (! $element instanceof ElementReference) {
            return null;
        }

        try {
            $name = $this->driver->callFunctionOn($element, self::NAME_SCRIPT);
        } catch (Throwable) {
            return null;
        }

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * This test's finished recording — the closing pass/fail moment
     * appended, ready to hand off to
     * {@see SuiteReport}. Null when
     * {@see recording()} was never called. $fallbackTitle is used only when
     * {@see recording()} was called without an explicit title.
     */
    public function finishedRecording(string $testId, bool $passed, ?ArtifactBag $diagnostics, string $fallbackTitle): ?TestRecording
    {
        if (! $this->recording->isActive()) {
            return null;
        }

        return $this->recording->finish($testId, $passed, $diagnostics, $fallbackTitle);
    }

    // ── Navigation ──────────────────────────────────────────────────────────

    public function visit(string $pathOrUrl): self
    {
        $this->recording->doing("Open {$pathOrUrl}");
        $this->driver->navigate($this->configuration->resolveUrl($pathOrUrl));

        return $this;
    }

    public function refresh(): self
    {
        $this->driver->reload();

        return $this;
    }

    public function back(): self
    {
        $this->driver->traverseHistory(-1);

        return $this;
    }

    public function forward(): self
    {
        $this->driver->traverseHistory(1);

        return $this;
    }

    // ── Actions (auto-wait for the element to be actionable) ────────────────

    public function click(string $target): self
    {
        $this->driver->clickElement($this->actionable($target, 'Click {name}', mode: self::RESOLVE_INTERACTIVE));

        return $this;
    }

    /**
     * Press a button: only a `<button>`, a submit/button/reset/image input or a
     * `[role=button]` element is considered, so a field labelled with the same
     * text can't take the press (#199). For anything else, use click().
     */
    public function press(string $button): self
    {
        $this->driver->clickElement($this->actionable($button, 'Press {name}', mode: self::RESOLVE_PRESSABLE));

        return $this;
    }

    /**
     * Run a callback with this browser, then continue the chain. Handy for
     * grouping assertions or extracting reusable, named assertion helpers.
     *
     * @param  callable(self): void  $callback
     */
    public function tap(callable $callback): self
    {
        $callback($this);

        return $this;
    }

    /**
     * Run a callback against a browser scoped to inside a container element, so
     * its selectors only resolve within that element. The outer chain continues
     * unscoped.
     *
     * @param  callable(self): void  $callback
     */
    public function within(string $target, callable $callback): self
    {
        $container = $this->resolveWaiting($target);
        $callback(new self($this->driver, $this->configuration, $this->resolver->within($container), $container, $this->recording));

        return $this;
    }

    public function doubleClick(string $target): self
    {
        $this->driver->doubleClickElement($this->actionable($target, 'Double-click {name}', mode: self::RESOLVE_INTERACTIVE));

        return $this;
    }

    public function rightClick(string $target): self
    {
        $this->driver->rightClickElement($this->actionable($target, 'Right-click {name}', mode: self::RESOLVE_INTERACTIVE));

        return $this;
    }

    public function hover(string $target): self
    {
        $element = $this->resolveWaiting($target);
        $this->recordGesture($element, $target, 'Hover over {name}');
        $this->driver->hoverElement($element);

        return $this;
    }

    /**
     * Scroll the target into view, centred vertically — scrolling every
     * scrollable ancestor as needed, so a row inside an `overflow: auto` pane is
     * reached as readily as one below the fold. Waits for the element to exist
     * but not to be clickable, so a test can deliberately reach a lazily-rendered
     * or lazily-loaded region (issue #117). The action verbs scroll on their own,
     * so this is for the cases where the scroll itself is the behaviour under
     * test — an infinite scroller, a scroll-spy nav, a lazy-loading list.
     */
    public function scrollTo(string $target): self
    {
        $this->driver->callFunctionOn(
            $this->resolveWaiting($target),
            'function(){ this.scrollIntoView({ behavior: "instant", block: "center", inline: "nearest" }); }',
        );

        return $this;
    }

    public function scrollToTop(): self
    {
        $this->driver->evaluateScript('window.scrollTo({ top: 0, left: 0, behavior: "instant" })');

        return $this;
    }

    public function scrollToBottom(): self
    {
        $this->driver->evaluateScript(
            'window.scrollTo({ top: document.documentElement.scrollHeight, left: 0, behavior: "instant" })',
        );

        return $this;
    }

    public function pressKey(string $key): self
    {
        $this->recording->doing("Press the {$key} key");
        $this->driver->pressKeys($key);

        return $this;
    }

    /**
     * Blur an element (or the currently-focused element when no target is given),
     * so "commit on blur" flows — inline edits, validate-on-blur fields — read as
     * behaviour rather than a `pressKey('Tab')` trick.
     *
     * Headless Firefox does not fire `blur`/`focusout` (the window is never
     * "focused": `document.hasFocus()` is false), so a real blur would silently
     * no-op and the commit would never run. This dispatches the events itself
     * **only when the browser didn't** — so it works headless, and does not
     * double-fire when running headed. See {@see currentPath()} neighbours in the
     * docs for the wider headless-focus note.
     */
    public function blur(?string $target = null): self
    {
        if ($target === null) {
            $this->driver->evaluateScript('(function () { const el = document.activeElement; '.self::BLUR_BODY.' })()');
        } else {
            $this->driver->callFunctionOn($this->resolveWaiting($target), 'function () { const el = this; '.self::BLUR_BODY.' }');
        }

        return $this;
    }

    /**
     * Drag the source element onto the target. Inside a `draggable="true"`
     * element this is native HTML5 drag-and-drop — dragstart through drop and
     * dragend, which Firefox's pointer input never completes. Otherwise it is
     * a pointer press-move-release with intermediate moves, the gesture
     * pointer-drag libraries (Sortable.js, vuedraggable, …) register.
     */
    public function drag(string $source, string $target): self
    {
        $from = $this->actionable($source, 'Drag {name} onto '.$this->quoteName($target));
        $onto = $this->resolveWaiting($target);

        if (! $this->driver->dragHtml5($from, $onto)) {
            $this->driver->dragElement($from, $onto);
        }

        return $this;
    }

    /**
     * Drag the source element to absolute viewport coordinates.
     */
    public function dragTo(string $source, int $x, int $y): self
    {
        $this->driver->dragElementTo($this->actionable($source, 'Drag {name}'), $x, $y);

        return $this;
    }

    public function dragUp(string $source, int $pixels): self
    {
        return $this->dragBy($source, 0, -$pixels);
    }

    public function dragDown(string $source, int $pixels): self
    {
        return $this->dragBy($source, 0, $pixels);
    }

    public function dragLeft(string $source, int $pixels): self
    {
        return $this->dragBy($source, -$pixels, 0);
    }

    public function dragRight(string $source, int $pixels): self
    {
        return $this->dragBy($source, $pixels, 0);
    }

    private function dragBy(string $source, int $dx, int $dy): self
    {
        $this->driver->dragElementBy($this->actionable($source, 'Drag {name}'), $dx, $dy);

        return $this;
    }

    public function choose(string $field, string $value): self
    {
        $this->driver->clickElement($this->actionable($this->radioSelector($field, $value), 'Choose {value} for '.$this->quoteName($field), $value));

        return $this;
    }

    public function upload(string $field, string $path): self
    {
        $element = $this->resolveWaiting($field);
        $this->recordGesture($element, $field, 'Attach {value} to {name}', basename($path));
        $this->driver->setFiles($element, $path);

        return $this;
    }

    public function fill(string $field, string $value): self
    {
        [$element, $info] = $this->textControl('fill', $field, 'Fill {name} with {value}', $value);

        // Firefox draws these as segmented pickers that drop typed text, which
        // would leave the field silently empty. Set the value as a picker
        // would, and refuse one the input sanitises away.
        if ($info->tag === 'input' && in_array($info->type, self::PICKER_INPUT_TYPES, true)) {
            $accepted = $this->driver->callFunctionOn($element, self::SET_PICKER_VALUE_SCRIPT, $value);
            if ($accepted !== $value) {
                throw UndrivableElementException::rejectedValue('fill', $field, $info->type, $value);
            }

            return $this;
        }

        $this->driver->callFunctionOn($element, $this->clearTextScript($info));
        $this->driver->typeInto($element, $value);

        return $this;
    }

    public function type(string $field, string $value): self
    {
        [$element] = $this->textControl('type', $field, 'Type {value} into {name}', $value);
        $this->driver->typeInto($element, $value);

        return $this;
    }

    public function clear(string $field): self
    {
        [$element, $info] = $this->textControl('clear', $field, 'Clear {name}');
        $this->driver->callFunctionOn($element, $this->clearTextScript($info));

        return $this;
    }

    /**
     * Choose a `<select>` option by its visible label or its value (label is the
     * common case when values are opaque ids). Use {@see selectByValue()} to
     * match the value only. Throws {@see OptionNotFoundException} if no option
     * matches.
     */
    public function select(string $field, string $value): self
    {
        return $this->selectOption($field, $value, byValueOnly: false);
    }

    public function selectByValue(string $field, string $value): self
    {
        return $this->selectOption($field, $value, byValueOnly: true);
    }

    /**
     * Choose an option from a **custom** (non-native) dropdown / combobox — the
     * WAI-ARIA pattern component libraries render instead of a `<select>`: a
     * trigger (or `role="combobox"` input) that reveals a `role="listbox"` of
     * `role="option"` elements. {@see select()} only drives a native `<select>`;
     * this opens the control by clicking `$field`, then clicks the option whose
     * visible text matches `$option`.
     *
     * The option is matched globally by `role="option"`, so it works even when the
     * list is portalled to the end of `<body>`. For a type-to-filter combobox,
     * `fill()` the field first to narrow the list, then call this.
     */
    public function chooseFromDropdown(string $field, string $option): self
    {
        $this->click($field);
        $this->click(sprintf('//*[@role="option"][normalize-space()=%s]', $this->xpathLiteral($option)));

        return $this;
    }

    public function check(string $field): self
    {
        $this->driver->callFunctionOn($this->checkable('check', $field, 'Tick {name}'), 'function(){ if (!this.checked) this.click(); }');

        return $this;
    }

    public function uncheck(string $field): self
    {
        $this->driver->callFunctionOn($this->checkable('uncheck', $field, 'Untick {name}'), 'function(){ if (this.checked) this.click(); }');

        return $this;
    }

    public function value(string $field): string
    {
        $value = $this->driver->callFunctionOn(
            $this->resolveWaiting($field),
            'function(){ return this.isContentEditable ? this.textContent : this.value; }',
        );

        return is_string($value) ? $value : '';
    }

    /**
     * Whether a checkbox or radio is currently checked.
     */
    public function isChecked(string $target): bool
    {
        return $this->driver->callFunctionOn(
            $this->resolveWaiting($target),
            'function(){ return !!this.checked; }',
        ) === true;
    }

    /**
     * Whether the target is the document's currently-focused element. Works in
     * headless (`document.activeElement` tracks focus even when the window
     * itself is not focused).
     */
    public function isFocused(string $target): bool
    {
        return $this->driver->callFunctionOn(
            $this->resolveWaiting($target),
            // When focus is inside a shadow root, document.activeElement is the
            // host, not the focused element — descend shadow roots to the real one.
            'function(){ let a = document.activeElement; while (a && a.shadowRoot && a.shadowRoot.activeElement) { a = a.shadowRoot.activeElement; } return a === this; }',
        ) === true;
    }

    /**
     * The selected option's value of a `<select>`, or null if the element is not
     * a select.
     */
    public function selected(string $field): ?string
    {
        $value = $this->driver->callFunctionOn(
            $this->resolveWaiting($field),
            'function(){ if (this.tagName.toLowerCase() !== "select") return null;'
            .' return this.multiple ? ((this.selectedOptions[0] || {}).value ?? null) : this.value; }',
        );

        return is_string($value) ? $value : null;
    }

    /**
     * The value of an attribute (`href`, `data-*`, `aria-*`, …), or null when the
     * attribute is absent.
     */
    public function attribute(string $target, string $name): ?string
    {
        $value = $this->driver->callFunctionOn(
            $this->resolveWaiting($target),
            'function(name){ return this.getAttribute(name); }',
            $name,
        );

        return is_string($value) ? $value : null;
    }

    // ── Native dialogs ──────────────────────────────────────────────────────

    /**
     * Answer the next `window.confirm` / `window.alert` with OK, optionally
     * asserting its wording (a substring is enough).
     *
     * Arrange this **before** the action that opens the dialog. A native dialog
     * blocks the page, so the click that triggered it does not complete until
     * the dialog is answered — there is no "after" to answer it in:
     *
     *     $this->browser()
     *         ->acceptDialog('Delete the preset')
     *         ->press('Delete preset')
     *         ->assertSee('deleted');
     *
     * A dialog nobody arranged an answer for is dismissed and the action fails
     * with {@see UnhandledDialogException} naming it, so an unexpected
     * confirmation is a one-line diagnosis rather than a wedged session.
     */
    public function acceptDialog(?string $expectedMessage = null): self
    {
        $this->driver->expectDialog(new DialogExpectation(accept: true, expectedMessage: $expectedMessage));

        return $this;
    }

    /**
     * Answer the next dialog with Cancel — the "keep it" branch of a destructive
     * confirmation. Arrange it before the action, as {@see acceptDialog()}.
     */
    public function dismissDialog(?string $expectedMessage = null): self
    {
        $this->driver->expectDialog(new DialogExpectation(accept: false, expectedMessage: $expectedMessage));

        return $this;
    }

    /**
     * Answer the next `window.prompt` with text (and OK). Arrange it before the
     * action, as {@see acceptDialog()}.
     */
    public function typeInDialog(string $text, ?string $expectedMessage = null): self
    {
        $this->driver->expectDialog(new DialogExpectation(accept: true, text: $text, expectedMessage: $expectedMessage));

        return $this;
    }

    /**
     * The message of the last dialog that appeared, or null if none has.
     */
    public function dialogMessage(): ?string
    {
        return $this->driver->lastDialog()?->message;
    }

    /**
     * Assert on the wording of the last dialog that appeared — the phrasing of a
     * destructive confirmation is often the thing worth testing. Runs after the
     * action, on the dialog the arranged answer already closed.
     */
    public function assertDialogMessage(string $expected, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => str_contains($this->dialogMessage() ?? '', $expected),
            fn () => Assert::assertStringContainsString(
                $expected,
                $this->dialogMessage() ?? '',
                'The last dialog did not say what was expected.',
            ),
            "assertDialogMessage(\"{$expected}\")",
            "The dialog says \"{$expected}\"",
            label: $label,
        );

        return $this;
    }

    // ── Cookies (state, not actions — no auto-wait) ─────────────────────────

    /**
     * Set a cookie. The domain defaults to the base-URL host and the path to
     * `/`; pass `domain`, `path`, `secure`, `httpOnly`, `sameSite`, or `expiry`
     * to override. Backed by BiDi storage, so HttpOnly cookies work and the
     * cookie is in place before the first navigation carries it.
     *
     * @param  array{domain?: string, path?: string, secure?: bool, httpOnly?: bool, sameSite?: string, expiry?: int}  $options
     */
    public function setCookie(string $name, string $value, array $options = []): self
    {
        $domain = $options['domain'] ?? $this->cookieDomain();
        unset($options['domain']);
        $this->driver->setCookie($name, $value, $domain, $this->cookieOrigin(), $options);

        return $this;
    }

    public function cookie(string $name): ?string
    {
        return $this->driver->getCookie($name, $this->cookieOrigin());
    }

    public function deleteCookie(string $name): self
    {
        $this->driver->deleteCookie($name, $this->cookieOrigin());

        return $this;
    }

    public function clearCookies(): self
    {
        $this->driver->clearCookies($this->cookieOrigin());

        return $this;
    }

    // ── Natural language ────────────────────────────────────────────────────

    /**
     * Run a natural-language step ("I fill \"Email\" with \"x\"") by parsing it
     * to a fluent call. A convenience layer over the same API — see
     * {@see Scenario} for the given/when/then form.
     */
    public function step(string $sentence): self
    {
        $step = StepParser::parse($sentence);
        $first = $step->arguments[0] ?? '';
        $second = $step->arguments[1] ?? '';

        match ($step->action) {
            'visit' => $this->visit($first),
            'fill' => $this->fill($first, $second),
            'type' => $this->type($first, $second),
            'clear' => $this->clear($first),
            'press' => $this->press($first),
            'click' => $this->click($first),
            'check' => $this->check($first),
            'uncheck' => $this->uncheck($first),
            'select' => $this->select($first, $second),
            'pressKey' => $this->pressKey($first),
            'scrollTo' => $this->scrollTo($first),
            'assertSee' => $this->assertSee($first),
            'assertDontSee' => $this->assertDontSee($first),
            'assertPathIs' => $this->assertPathIs($first),
            'assertTitleIs' => $this->assertTitleIs($first),
            default => throw UnknownStepException::for($sentence),
        };

        return $this;
    }

    // ── Explicit waits (throw on timeout) ───────────────────────────────────

    public function waitForText(string $text): self
    {
        return $this->awaitOrThrow(
            $this->configuration->timeouts->default,
            fn (): bool => str_contains($this->visibleText(), $text),
            "Timed out waiting to see \"{$text}\".",
            "Waiting until \"{$text}\" is shown",
        );
    }

    public function waitUntilMissing(string $text): self
    {
        return $this->awaitOrThrow(
            $this->configuration->timeouts->default,
            fn (): bool => ! str_contains($this->visibleText(), $text),
            "Timed out waiting for \"{$text}\" to disappear.",
            "Waiting until \"{$text}\" is gone",
        );
    }

    public function waitForPath(string $path): self
    {
        return $this->awaitOrThrow(
            $this->configuration->timeouts->navigation,
            fn (): bool => $this->currentPath() === $path,
            "Timed out waiting for the path to become \"{$path}\".",
            "Waiting until the page is {$path}",
        );
    }

    public function waitForUrl(string $url): self
    {
        $expected = $this->configuration->resolveUrl($url);

        return $this->awaitOrThrow(
            $this->configuration->timeouts->navigation,
            fn (): bool => $this->currentUrl() === $expected,
            "Timed out waiting for the URL to become \"{$expected}\".",
            "Waiting until the address is {$url}",
        );
    }

    /**
     * Poll a JavaScript expression until it evaluates truthy — for page state
     * the DOM doesn't render as text (store readiness, a derived flag, a chart
     * library's data). Built on {@see evaluate()}; promises are awaited. $label
     * is what the recording calls the wait, in place of the script.
     */
    public function waitForExpression(string $expression, ?int $timeoutMs = null, ?string $label = null): self
    {
        return $this->awaitOrThrow(
            $timeoutMs ?? $this->configuration->timeouts->default,
            fn (): bool => (bool) $this->evaluate($expression),
            "Timed out waiting for the expression to become truthy: {$expression}",
            $label === null ? 'Waiting for a condition on the page' : "Waiting for: {$label}",
        );
    }

    // ── Queries ─────────────────────────────────────────────────────────────

    public function currentUrl(): string
    {
        return $this->driver->currentUrl();
    }

    /**
     * The path of the current URL, with the `#fragment` appended when one is
     * present — so hash routes (`/app/#/active`) are assertable with
     * {@see assertPathIs()} and {@see waitForPath()}. A fragment-free URL is
     * unchanged (`/foo` stays `/foo`). The query string is not included.
     */
    public function currentPath(): string
    {
        $url = $this->driver->currentUrl();
        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? $path : '';

        $fragment = parse_url($url, PHP_URL_FRAGMENT);

        return is_string($fragment) && $fragment !== '' ? $path.'#'.$fragment : $path;
    }

    public function title(): string
    {
        return $this->driver->title();
    }

    /**
     * Evaluate a JavaScript expression in the page and return its value. Promises
     * are awaited, so an async IIFE resolves to its value:
     *
     *     $browser->evaluate('document.title');
     *     $browser->evaluate('(async () => (await fetch("/__test__/login", {method:"POST"})).status)()');
     *
     * The generic escape hatch for the cases the fluent verbs don't model. State,
     * not an action — it does not auto-wait.
     */
    public function evaluate(string $script): mixed
    {
        return $this->driver->evaluateScript($script);
    }

    /**
     * The recent BiDi command trace — useful for debugging or asserting on what
     * the browser actually did.
     */
    public function trace(): BiDiTrace
    {
        return $this->driver->trace();
    }

    // ── Assertions (retry until they pass or the timeout elapses) ───────────

    public function assertSee(string $text, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => str_contains($this->visibleText(), $text),
            fn () => Assert::assertStringContainsString($text, $this->visibleText(), "Expected to see \"{$text}\" on the page."),
            "assertSee(\"{$text}\")",
            "\"{$text}\" is shown",
            label: $label,
            mark: fn (): ?array => $this->textMark($text),
        );

        return $this;
    }

    public function assertDontSee(string $text, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => ! str_contains($this->visibleText(), $text),
            fn () => Assert::assertStringNotContainsString($text, $this->visibleText(), "Did not expect to see \"{$text}\" on the page."),
            "assertDontSee(\"{$text}\")",
            "\"{$text}\" is not shown",
            label: $label,
            mark: fn (): array => $this->noteMark("Not on the page: \"{$text}\""),
        );

        return $this;
    }

    public function assertUrlIs(string $url, ?string $label = null): self
    {
        $expected = $this->configuration->resolveUrl($url);
        $this->verify(
            fn (): bool => $this->currentUrl() === $expected,
            fn () => Assert::assertSame($expected, $this->currentUrl()),
            "assertUrlIs(\"{$url}\")",
            "The address is {$url}",
            label: $label,
            mark: fn (): array => $this->noteMark("Address: {$expected}"),
        );

        return $this;
    }

    public function assertPathIs(string $path, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->currentPath() === $path,
            fn () => Assert::assertSame($path, $this->currentPath()),
            "assertPathIs(\"{$path}\")",
            "The page is {$path}",
            label: $label,
            mark: fn (): array => $this->noteMark("Address: {$path}"),
        );

        return $this;
    }

    public function assertTitleIs(string $title, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->title() === $title,
            fn () => Assert::assertSame($title, $this->title()),
            "assertTitleIs(\"{$title}\")",
            "The page is titled \"{$title}\"",
            label: $label,
            mark: fn (): array => $this->noteMark("Tab title: {$title}"),
        );

        return $this;
    }

    public function assertValue(string $field, string $expected, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->value($field) === $expected,
            fn () => Assert::assertSame($expected, $this->value($field), "Field \"{$field}\" had an unexpected value."),
            "assertValue(\"{$field}\", \"{$expected}\")",
            "{name} is \"{$expected}\"",
            $field,
            label: $label,
        );

        return $this;
    }

    public function assertVisible(string $target, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->isVisibleNow($target),
            fn () => Assert::assertTrue($this->isVisibleNow($target), "Expected \"{$target}\" to be visible."),
            "assertVisible(\"{$target}\")",
            '{name} is visible',
            $target,
            label: $label,
        );

        return $this;
    }

    public function assertMissing(string $target, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => ! $this->isVisibleNow($target),
            fn () => Assert::assertFalse($this->isVisibleNow($target), "Expected \"{$target}\" to be missing or hidden."),
            "assertMissing(\"{$target}\")",
            '{name} is not visible',
            $target,
            label: $label,
            mark: fn (): array => $this->noteMark("Not visible: {$this->quoteName($target)}"),
        );

        return $this;
    }

    public function assertTextNear(string $near, string $text, ?string $label = null): self
    {
        $script = $this->textNearScript($near, $text);
        $this->verify(
            fn (): bool => $this->driver->evaluateScript($script) === true,
            fn () => Assert::assertTrue(
                $this->driver->evaluateScript($script) === true,
                "Expected to see \"{$text}\" near \"{$near}\".",
            ),
            "assertTextNear(\"{$near}\", \"{$text}\")",
            "\"{$text}\" is shown near \"{$near}\"",
            label: $label,
            mark: fn (): ?array => $this->textMark($text),
        );

        return $this;
    }

    // ── Form-control state assertions (retry until they pass) ───────────────

    public function assertChecked(string $target, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->isChecked($target),
            fn () => Assert::assertTrue($this->isChecked($target), "Expected \"{$target}\" to be checked."),
            "assertChecked(\"{$target}\")",
            '{name} is checked',
            $target,
            label: $label,
        );

        return $this;
    }

    public function assertNotChecked(string $target, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => ! $this->isChecked($target),
            fn () => Assert::assertFalse($this->isChecked($target), "Expected \"{$target}\" not to be checked."),
            "assertNotChecked(\"{$target}\")",
            '{name} is not checked',
            $target,
            label: $label,
        );

        return $this;
    }

    public function assertFocused(string $target, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->isFocused($target),
            fn () => Assert::assertTrue($this->isFocused($target), "Expected \"{$target}\" to be focused."),
            "assertFocused(\"{$target}\")",
            '{name} has focus',
            $target,
            label: $label,
        );

        return $this;
    }

    public function assertNotFocused(string $target, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => ! $this->isFocused($target),
            fn () => Assert::assertFalse($this->isFocused($target), "Expected \"{$target}\" not to be focused."),
            "assertNotFocused(\"{$target}\")",
            '{name} does not have focus',
            $target,
            label: $label,
        );

        return $this;
    }

    public function assertRadioSelected(string $field, string $value, ?string $label = null): self
    {
        return $this->assertChecked($this->radioSelector($field, $value), $label);
    }

    public function assertRadioNotSelected(string $field, string $value, ?string $label = null): self
    {
        return $this->assertNotChecked($this->radioSelector($field, $value), $label);
    }

    public function assertSelected(string $field, string $value, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->selected($field) === $value,
            fn () => Assert::assertSame($value, $this->selected($field), "Expected \"{$field}\" to have \"{$value}\" selected."),
            "assertSelected(\"{$field}\", \"{$value}\")",
            "{name} has \"{$value}\" selected",
            $field,
            label: $label,
        );

        return $this;
    }

    public function assertNotSelected(string $field, string $value, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->selected($field) !== $value,
            fn () => Assert::assertNotSame($value, $this->selected($field), "Expected \"{$field}\" not to have \"{$value}\" selected."),
            "assertNotSelected(\"{$field}\", \"{$value}\")",
            "{name} does not have \"{$value}\" selected",
            $field,
            label: $label,
        );

        return $this;
    }

    public function assertEnabled(string $target, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => ! $this->isDisabled($target),
            fn () => Assert::assertFalse($this->isDisabled($target), "Expected \"{$target}\" to be enabled."),
            "assertEnabled(\"{$target}\")",
            '{name} is enabled',
            $target,
            label: $label,
        );

        return $this;
    }

    public function assertDisabled(string $target, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->isDisabled($target),
            fn () => Assert::assertTrue($this->isDisabled($target), "Expected \"{$target}\" to be disabled."),
            "assertDisabled(\"{$target}\")",
            '{name} is disabled',
            $target,
            label: $label,
        );

        return $this;
    }

    public function assertAttribute(string $target, string $name, string $expected, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->attribute($target, $name) === $expected,
            fn () => Assert::assertSame($expected, $this->attribute($target, $name), "Attribute \"{$name}\" of \"{$target}\" had an unexpected value."),
            "assertAttribute(\"{$target}\", \"{$name}\", \"{$expected}\")",
            "{name} has {$name} \"{$expected}\"",
            $target,
            label: $label,
        );

        return $this;
    }

    public function assertAttributeContains(string $target, string $name, string $needle, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => str_contains($this->attribute($target, $name) ?? '', $needle),
            fn () => Assert::assertStringContainsString(
                $needle,
                $this->attribute($target, $name) ?? '',
                "Attribute \"{$name}\" of \"{$target}\" did not contain \"{$needle}\".",
            ),
            "assertAttributeContains(\"{$target}\", \"{$name}\", \"{$needle}\")",
            "{name} has {$name} containing \"{$needle}\"",
            $target,
            label: $label,
        );

        return $this;
    }

    // ── JavaScript state probes (retry until they pass) ─────────────────────

    /**
     * Assert that a JavaScript expression evaluates truthy, retrying until it
     * does or the timeout elapses — the auto-wait counterpart to {@see evaluate()}
     * for state the DOM doesn't render as text. $message explains a failure;
     * $label is what the recording calls the proof, in place of the script.
     */
    public function assertExpression(string $expression, string $message = '', ?string $label = null): self
    {
        $this->verify(
            fn (): bool => (bool) $this->evaluate($expression),
            fn () => Assert::assertTrue(
                (bool) $this->evaluate($expression),
                $message !== '' ? $message : "Expected this expression to be truthy: {$expression}",
            ),
            "assertExpression(\"{$expression}\")",
            'A condition on the page holds',
            label: $label,
        );

        return $this;
    }

    /**
     * Assert that a JavaScript expression equals an expected (serialisable)
     * value, retrying until it matches — so a failure shows expected-vs-actual.
     * $message explains a failure; $label is what the recording calls the
     * proof, in place of the script.
     */
    public function assertExpressionEquals(string $expression, mixed $expected, string $message = '', ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->evaluate($expression) == $expected,
            fn () => Assert::assertEquals(
                $expected,
                $this->evaluate($expression),
                $message !== '' ? $message : "Expression did not equal the expected value: {$expression}",
            ),
            "assertExpressionEquals(\"{$expression}\", ".$this->describeValue($expected).')',
            'A value on the page is '.$this->describeValue($expected),
            label: $label,
        );

        return $this;
    }

    // ── Network observation ─────────────────────────────────────────────────

    /**
     * Wait until a request whose URL matches has been sent — synchronise on the
     * network instead of polling the DOM. The pattern is a substring, or a glob
     * with `*` wildcards (e.g. `*​/api/search*`).
     */
    public function waitForRequest(string $pattern): self
    {
        return $this->awaitOrThrow(
            $this->configuration->timeouts->navigation,
            fn (): bool => $this->matchingRequests($pattern) !== [],
            "Timed out waiting for a request matching \"{$pattern}\".",
            "Waiting for a request to {$pattern}",
        );
    }

    /**
     * Wait until a matching request has *completed* (a response arrived).
     */
    public function waitForResponse(string $pattern): self
    {
        return $this->awaitOrThrow(
            $this->configuration->timeouts->navigation,
            fn (): bool => $this->matchingResponses($pattern) !== [],
            "Timed out waiting for a response matching \"{$pattern}\".",
            "Waiting for a response from {$pattern}",
        );
    }

    public function assertRequested(string $pattern, ?string $label = null): self
    {
        $this->verify(
            fn (): bool => $this->matchingRequests($pattern) !== [],
            fn () => Assert::assertNotEmpty($this->matchingRequests($pattern), "Expected a request matching \"{$pattern}\"."),
            "assertRequested(\"{$pattern}\")",
            "A request to {$pattern} was sent",
            label: $label,
        );

        return $this;
    }

    public function assertNotRequested(string $pattern, ?string $label = null): self
    {
        $this->verify(
            null,
            fn () => Assert::assertEmpty(
                $this->matchingRequests($pattern),
                "Did not expect a request matching \"{$pattern}\".",
            ),
            "assertNotRequested(\"{$pattern}\")",
            "No request to {$pattern} was sent",
            label: $label,
        );

        return $this;
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /**
     * Waits until the element is "actionable" in the Playwright sense: visible,
     * layout-stable (not mid-transition), and actually receiving pointer events
     * at its click point (nothing painted on top). Returns the element once the
     * injected check reports `ok`; on timeout it throws naming the last reason
     * (e.g. `occluded:.modal-backdrop`, `unstable`, `transparent`) so a
     * swallowed click surfaces as a useful error instead of a silent no-op.
     *
     * $does and $value caption the gesture; see {@see recordGesture()}.
     */
    private function actionable(string $target, string $does, string $value = '', string $mode = self::RESOLVE_ANY): ElementReference
    {
        $this->recording->waiting('Waiting for '.$this->quoteName($target).' to be ready');
        $element = $this->awaitActionable($this->resolveWaiting($target, $mode), $target);
        $this->recordGesture($element, $target, $does, $value);

        return $element;
    }

    /**
     * Wait for an already-resolved element to pass the pointer-actionability
     * probe, throwing a {@see TimeoutException} that names the last failure
     * reason. Split out from {@see actionable()} so verbs that resolve their
     * target specially (check()/uncheck()) can reuse the probe.
     */
    private function awaitActionable(ElementReference $element, string $target): ElementReference
    {
        $reason = 'unknown';
        $ok = $this->wait(
            $this->configuration->timeouts->default,
            function () use ($element, &$reason): bool {
                $result = $this->driver->callFunctionOn($element, self::ACTIONABLE_JS);
                $reason = is_string($result) ? $result : 'unknown';

                return $reason === 'ok';
            },
        );

        if (! $ok) {
            $exception = new TimeoutException("Timed out waiting for \"{$target}\" to become actionable ({$reason}).");
            $this->recording->captureFailure($exception);

            throw $exception;
        }

        return $element;
    }

    /**
     * While a beat is being recorded, photograph the page with the element a
     * gesture is about to act on marked out — where it is, and for a
     * `<select>` what it offers — so the report can show the gesture itself
     * and not only its result. Measured, never drawn into the page under
     * test; a failure to measure is swallowed rather than failing the test.
     *
     * $does says what the gesture is, for a person: `{name}` stands for the
     * element, `{value}` for $value, which a password field masks.
     */
    private function recordGesture(ElementReference $element, string $target, string $does, string $value = ''): void
    {
        if (! $this->recording->isInBeat()) {
            $this->recording->doing(null);

            return;
        }

        try {
            $json = $this->driver->callFunctionOn(
                $element,
                'function(){ const r = this.getBoundingClientRect(); const select = this.tagName === "SELECT";'
                .' return JSON.stringify({ name: ('.self::NAME_SCRIPT.').call(this), secret: this.type === "password",'
                .' overlay: { x: r.x, y: r.y, w: r.width, h: r.height, vw: innerWidth, vh: innerHeight,'
                .' options: select ? Array.from(this.options, o => o.text.trim()) : null,'
                .' selected: select && this.selectedIndex >= 0 ? this.options[this.selectedIndex].text.trim() : null } }); }',
            );
            $gesture = is_string($json) ? json_decode($json, true) : null;
        } catch (Throwable) {
            $gesture = null;
        }

        $gesture = is_array($gesture) ? $gesture : [];
        $isSelector = preg_match(self::SELECTOR_PATTERN, $target) === 1;
        $name = $isSelector && is_string($gesture['name'] ?? null) && $gesture['name'] !== '' ? $gesture['name'] : $target;
        // Unmeasured counts as secret: the caption must never be what leaks a password.
        $shown = ($gesture['secret'] ?? true) === false ? $value : '••••••';
        $this->recording->doing(strtr($does, ['{name}' => $this->quoteName($name), '{value}' => "\"{$shown}\""]));

        if (is_array($gesture['overlay'] ?? null)) {
            /** @var array<string, mixed> $overlay */
            $overlay = $gesture['overlay'];
            $this->recording->sample($overlay);
        }
    }

    private function selectOption(string $field, string $value, bool $byValueOnly): self
    {
        $does = 'Choose {value} from {name}';
        $select = $this->drivable('select', $field, $does, $value);
        $matched = $this->driver->callFunctionOn(
            $select,
            'function(v, byValue){'
            .' for (const o of this.options) {'
            .'  if (o.value === v || (byValue !== "1" && o.text.trim() === v)) {'
            .'   this.value = o.value; this.dispatchEvent(new Event("change", { bubbles: true })); return true; } }'
            .' return false; }',
            $value,
            $byValueOnly ? '1' : '0',
        );

        if ($matched !== true) {
            throw OptionNotFoundException::for($field, $value, $byValueOnly);
        }

        // A second frame, now with the chosen option selected — the option
        // list is set by script and never opens, so this pair is the only
        // way a recording can show a choice being made.
        $this->recordGesture($select, $field, $does, $value);

        return $this;
    }

    /**
     * Resolve an actionable element for a text verb (`fill`/`type`/`clear`) and
     * verify it has settable text — an `<input>`/`<textarea>` value, or a
     * `contenteditable` element (#80). Throws otherwise (#77).
     *
     * @return array{0: ElementReference, 1: ElementInfo}
     */
    private function textControl(string $verb, string $field, string $does, string $value = ''): array
    {
        $element = $this->actionable($field, $does, $value);
        $info = $this->elementInfo($element);

        $hasValue = $info->tag === 'textarea'
            || ($info->tag === 'input' && ! in_array($info->type, ['checkbox', 'radio', 'file', 'submit', 'button', 'reset', 'image'], true));

        if (! $hasValue && ! $info->editable) {
            throw UndrivableElementException::for($verb, $field, $info->describe(), 'value');
        }

        return [$element, $info];
    }

    private function clearTextScript(ElementInfo $info): string
    {
        return $info->editable
            ? 'function(){ this.textContent = ""; this.dispatchEvent(new Event("input", { bubbles: true })); }'
            : 'function(){ this.value = ""; this.dispatchEvent(new Event("input", { bubbles: true })); }';
    }

    /**
     * Resolve an actionable `<select>` for select()/selectByValue(), throwing
     * {@see UndrivableElementException} rather than silently no-opping when the
     * target isn't a native select (#77).
     */
    private function drivable(string $verb, string $field, string $does, string $value): ElementReference
    {
        $element = $this->actionable($field, $does, $value);

        $info = $this->elementInfo($element);
        if ($info->tag !== 'select') {
            throw UndrivableElementException::for($verb, $field, $info->describe(), 'select');
        }

        return $element;
    }

    /**
     * Resolve a checkbox/radio for check()/uncheck() — including one behind a
     * text label associated by wrapping, `for=`, or adjacency (#138) — and verify
     * it really is a checkbox or radio (#77).
     *
     * Unlike the pointer verbs, check()/uncheck() drive the control with a
     * synthetic `this.click()`, which a visually-hidden real input backing a
     * styled label still receives — the ubiquitous custom checkbox/radio/toggle
     * pattern (`opacity: 0`, `pointer-events: none`). So this deliberately skips
     * the pointer-actionability probe and waits only for the element to exist and
     * be enabled (#139).
     */
    private function checkable(string $verb, string $field, string $does): ElementReference
    {
        $element = $this->resolveCheckableWaiting($field);

        $enabled = $this->wait(
            $this->configuration->timeouts->default,
            fn (): bool => $this->driver->callFunctionOn($element, 'function(){ return !this.disabled; }') === true,
        );
        if (! $enabled) {
            throw new TimeoutException("Timed out waiting for \"{$field}\" to become actionable (disabled).");
        }

        $info = $this->elementInfo($element);
        if ($info->tag !== 'input' || ! in_array($info->type, ['checkbox', 'radio'], true)) {
            throw UndrivableElementException::for($verb, $field, $info->describe(), 'checkable');
        }

        $this->recordGesture($element, $field, $does);

        return $element;
    }

    private function resolveCheckableWaiting(string $target): ElementReference
    {
        $element = null;
        $this->wait($this->configuration->timeouts->default, function () use ($target, &$element): bool {
            try {
                $element = $this->resolver->resolveCheckable($target);

                return true;
            } catch (ElementNotFoundException) {
                return false;
            }
        });

        return $element ?? $this->resolver->resolveCheckable($target);
    }

    private function elementInfo(ElementReference $element): ElementInfo
    {
        $json = $this->driver->callFunctionOn(
            $element,
            'function(){ return JSON.stringify({'
            .' tag: this.tagName.toLowerCase(),'
            .' type: (this.type || "").toLowerCase(),'
            .' editable: !!this.isContentEditable }); }',
        );

        return ElementInfo::fromJson(is_string($json) ? $json : '');
    }

    private function resolveWaiting(string $target, string $mode = self::RESOLVE_ANY): ElementReference
    {
        $element = null;
        $this->wait($this->configuration->timeouts->default, function () use ($target, $mode, &$element): bool {
            $element = $this->resolveNow($target, $mode);

            return $element instanceof ElementReference;
        });

        if ($element instanceof ElementReference) {
            return $element;
        }

        // On timeout, resolve once more so the rich ElementNotFoundException (with
        // its attempt list) surfaces instead of a bare null.
        try {
            return $this->resolveElement($target, $mode);
        } catch (Throwable $e) {
            $this->recording->captureFailure($e);

            throw $e;
        }
    }

    private function resolveNow(string $target, string $mode = self::RESOLVE_ANY): ?ElementReference
    {
        try {
            return $this->resolveElement($target, $mode);
        } catch (ElementNotFoundException) {
            return null;
        }
    }

    private function resolveElement(string $target, string $mode): ElementReference
    {
        return match ($mode) {
            self::RESOLVE_INTERACTIVE => $this->resolver->resolveInteractive($target),
            self::RESOLVE_PRESSABLE => $this->resolver->resolvePressable($target),
            default => $this->resolver->resolve($target),
        };
    }

    private function isVisibleNow(string $target): bool
    {
        $element = $this->resolveNow($target);
        if (! $element instanceof ElementReference) {
            return false;
        }

        return $this->driver->callFunctionOn(
            $element,
            'function(){ const r = this.getBoundingClientRect(); const s = getComputedStyle(this);'
            .' return !!(r.width || r.height) && s.visibility !== "hidden" && s.display !== "none"; }',
        ) === true;
    }

    /**
     * @param  callable(): bool  $condition
     */
    private function awaitOrThrow(int $timeoutMs, callable $condition, string $message, string $waiting): self
    {
        $this->recording->waiting($waiting);
        if (! $this->wait($timeoutMs, $condition)) {
            throw new TimeoutException($message);
        }
        $this->recording->doing(null);

        return $this;
    }

    /**
     * @param  callable(): bool  $condition
     */
    private function wait(int $timeoutMs, callable $condition): bool
    {
        return new Waiter($timeoutMs)->until(function () use ($condition): bool {
            if ($condition()) {
                return true;
            }

            // Still waiting — photograph what the page is doing meanwhile.
            $this->recording->sample();

            return false;
        });
    }

    private function textNearScript(string $near, string $text): string
    {
        $nearJson = json_encode($near, JSON_THROW_ON_ERROR);
        $textJson = json_encode($text, JSON_THROW_ON_ERROR);

        return '(function(near, text){'
            .' const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);'
            .' let node; while (node = walker.nextNode()) {'
            .'  if (node.textContent.includes(near)) {'
            .'   let el = node.parentElement;'
            .'   for (let i = 0; i < 3 && el; i++) { if (el.textContent.includes(text)) return true; el = el.parentElement; }'
            .'  } }'
            .' return false;'
            ."})({$nearJson}, {$textJson})";
    }

    /**
     * The page's (or scope's) visible text. `innerText` stops at shadow
     * boundaries, so this also appends the text content of every open shadow root
     * — otherwise a web-component app (#151) would look empty to assertSee().
     */
    private function visibleText(): string
    {
        $text = $this->scope instanceof ElementReference
            ? $this->driver->callFunctionOn($this->scope, 'function(){ const r = this; '.self::VISIBLE_TEXT_BODY.' }')
            : $this->driver->evaluateScript('(function(){ const r = document.body; '.self::VISIBLE_TEXT_BODY.' })()');

        return is_string($text) ? $text : '';
    }

    private function isDisabled(string $target): bool
    {
        return $this->driver->callFunctionOn(
            $this->resolveWaiting($target),
            'function(){ return !!this.disabled; }',
        ) === true;
    }

    private function radioSelector(string $field, string $value): string
    {
        return sprintf('[type="radio"][name=%s][value=%s]', $this->cssQuote($field), $this->cssQuote($value));
    }

    private function cssQuote(string $value): string
    {
        return '"'.addcslashes($value, '"\\').'"';
    }

    /**
     * An XPath string literal that survives embedded quotes (via `concat()` when
     * the value contains both kinds).
     */
    private function xpathLiteral(string $value): string
    {
        if (! str_contains($value, '"')) {
            return '"'.$value.'"';
        }

        if (! str_contains($value, "'")) {
            return "'".$value."'";
        }

        return 'concat("'.str_replace('"', '",\'"\',"', $value).'")';
    }

    /**
     * @return list<NetworkRecord>
     */
    private function matchingRequests(string $pattern): array
    {
        return array_values(array_filter(
            $this->driver->networkLog(),
            fn (NetworkRecord $record): bool => $this->urlMatches($pattern, $record->url),
        ));
    }

    /**
     * @return list<NetworkRecord>
     */
    private function matchingResponses(string $pattern): array
    {
        return array_values(array_filter(
            $this->matchingRequests($pattern),
            static fn (NetworkRecord $record): bool => $record->status !== null,
        ));
    }

    private function urlMatches(string $pattern, string $url): bool
    {
        if (str_contains($pattern, '*')) {
            return preg_match('#'.str_replace('\*', '.*', preg_quote($pattern, '#')).'#', $url) === 1;
        }

        return str_contains($url, $pattern);
    }

    private function cookieDomain(): string
    {
        $host = parse_url($this->configuration->baseUrl, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'localhost';
    }

    private function cookieOrigin(): string
    {
        $parts = parse_url($this->configuration->baseUrl);
        $scheme = is_array($parts) && is_string($parts['scheme'] ?? null) ? $parts['scheme'] : 'http';
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? $parts['host'] : 'localhost';
        $port = is_array($parts) && is_int($parts['port'] ?? null) ? ':'.$parts['port'] : '';

        return "{$scheme}://{$host}{$port}";
    }
}
