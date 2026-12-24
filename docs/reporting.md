# Reporting

Record a test as a browsable HTML report — a screenshot at each meaningful moment, captioned and timed, with a click-through timeline instead of a wall of terminal output.

WebDriver BiDi has no screencast API and the driver is single-threaded, so a frame can only be captured between commands — this isn't a screen recording, it's closer to a trace viewer: meaningful states, not motion.

## Recording a test

Turn recording on with `Browser::recording()`, then wrap each labelled beat's gestures in `Browser::beat()`'s closure — the chain never breaks, and `$browser` never needs to be hoisted out into a local variable first, since the closure receives it as its own `$b` parameter:

```php
public function test_guest_can_log_in(): void
{
    $this->browser()->visit('/login')->recording('Guest logs in')
        ->beat('Fill in credentials', fn (Browser $b) => $b
            ->fill('Email', 'bryan@example.com')
            ->fill('Password', 'password'))
        ->beat('Log in', fn (Browser $b) => $b->press('Log in'))
        ->assertSee('Dashboard');
}
```

- `recording(?string $title = null)` — turns recording on for this test. Worth titling by hand, since a good title is a sentence a teammate can skim; left unset, it falls back to the test method's name turned into a sentence (`test_guest_can_log_in` → "Guest can log in"). A test that never calls this pays no screenshot cost and behaves exactly as before.
- `beat($label, $body)` — the one marker verb. Captures a "before" moment, runs `$body($browser)`, then captures a timed "after" moment. `$body` always runs — recording only ever changes whether a beat is photographed, never whether it happens — so a beat behaves identically whether or not `recording()` was called. Grouping several gestures under one beat (a compound filter, a multi-field form) is an editorial choice, not something counted for you. A beat opened inside another is part of the outer one: the outer label is the step, and the inner label is dropped. So a helper can label its own work with `beat()` and still be called from inside a caller's beat.
- Gestures and waits caption themselves too, on a second line under the beat's label: `Click “Save”`, `Fill “Email” with "a@example.com"`, `Waiting until "Saved" is shown`. Whatever goes into a password field is masked. `waitForExpression()` takes a `label:`, since a script says little about what is being waited for.
- Assertions caption themselves — no verb, no label, and they don't need to be inside a beat's closure. Every `assertX()` call captures its own proof moment while recording is active, in plain English: `"Dashboard" is shown`, `“Minimum” is "1"`. An element targeted by a selector is named by its aria-label, label, placeholder, title or short text. Every assertion takes a `label:` that replaces the caption, for when the automatic one says too little: `assertVisible('.results', label: 'The results are listed')`. The exact call is kept in the report's outline either way, and an assertion's `$message` stays its failure explanation.
- `as($person)` — says who is at the browser from here on, for a story told by several people: `$this->loginAs($customer)->as('Customer')`. Each person is named on their steps, in a colour of their own. It is a label only; signing them in is still the test's job.
- `prove($claim, $checks)` — proves something the page can't show, such as what was saved. `$checks` makes ordinary PHPUnit assertions:

```php
->prove('The order is saved as paid', function () use ($order): void {
    self::assertSame('paid', $order->fresh()->status);
})
```

The player dims the page and shows the claim over it, with the number of assertions that passed. Hover over the claim in the outline for the code that backs it. The checks run whether or not the test is recording, and a claim whose checks assert nothing fails, since it proved nothing.

### Recording from the start, and setup helpers

`recording()` sits in the chain, so anything a helper did before it (logging in, opening the page under test) goes unrecorded. Put `#[Record]` on the test method, or on the class to cover every test in it, and recording is on from the browser's first command:

```php
use Vusys\Tetryon\PHPUnit\Record;

#[Record('A user reorders fields by dragging')]
public function test_user_can_reorder_fields(): void
{
    $this->openSchemaEditor($user, $schema)          // recorded, and labelled by the helper
        ->beat('Drag the second field to the top', fn (Browser $b) => $b->dragUp(...));
}

protected function openSchemaEditor(User $user, Schema $schema): Browser
{
    return $this->browser()->beat('Open the schema editor', fn (Browser $b) => $this
        ->loginAs($user)
        ->visit(route('schemas.edit', $schema, absolute: false)));
}
```

A method's attribute wins over its class's; the title works like `recording()`'s. A helper labelling its own work this way is safe to call from inside a caller's beat too, since a beat inside a beat is part of the outer one.

`unrecorded($body)` runs setup that isn't part of the story without photographing it. The Laravel `loginAs()` uses it, so the testing-only login route never appears in a recording. `isRecording()` says whether recording is on.

The closure is the point, not ceremony: a gesture has to be lexically inside some beat's body to be captured at all, rather than "belongs to whatever beat came before it" being a convention you hold in your head. It isn't airtight — nothing stops a bare `$browser->click(...)` outside any beat, and that gesture will run exactly as normal but leave no trace in the report — but it makes the correct shape the natural one to reach for.

The closing moment — passed or failed — is appended automatically once the test finishes; you don't call anything for that yourself. The step count shown in the report ("step 3/6") is derived from the beats actually reached, not a number you declare and keep in sync by hand.

If a gesture or assertion fails (most commonly an unresolved selector, or a failed assertion), the recording captures that failure as its own moment — captioned with what failed, carrying the selector-resolution trace when available — and rethrows. The test still fails normally; the report just shows exactly where and why.

A beat's body doesn't have to call a `Browser` method at all — that's also how a non-browser wait (a database poll after an optimistic UI save) sits between two beats without breaking the chain:

```php
$this->browser()->recording('Answer and submit')
    ->beat('Answer the question', fn (Browser $b) => $b->click('Yes'))
    ->beat('Persist', fn () => $this->waitForAnswersPersisted($record, 1))
    ->beat('Submit', fn (Browser $b) => $b->click('Submit'));
```

### What a beat photographs

A beat is more than a "before" and an "after". While recording, three things add frames inside it — each kept only when the page actually looks different from the frame before, so a page that sits still costs nothing:

- **Waiting.** Every `Browser` wait — `waitForText()`, `waitForPath()`, the auto-wait before a gesture, a retrying assertion — photographs the page each time it polls and comes up empty. A slow step (a form submitting, a page navigating) is recorded as the states it actually passed through, not as one still held for its whole duration.
- **Gestures.** As a gesture's target becomes actionable, the frame records where that element is, and the report draws a ring around it. For a native `<select>` it also records the options and which is selected, once as the gesture lands and once more after the choice — `select()` sets the value by script and the browser's own option list never opens, so the report draws the list itself. Nothing is drawn into the page under test.
- **Proofs.** When an assertion passes, the frame records what it matched, and the report draws a green ring around it: the words `assertSee()` found, or the element `assertVisible()`, `assertValue()` and the other element assertions looked at. Text that appears more than once is marked where it can first be seen. A proof with no place in the picture gets a note instead: the address for `assertPathIs()`, the tab title, what is *not* there for `assertDontSee()` and `assertMissing()`, or that the match is outside this view. `assertExpression()` and the network assertions have nothing to point at and are captioned only.
- **Settling.** Once the body returns, the beat waits for the page to finish loading (images, stylesheets and web fonts, for at most two seconds), then keeps photographing until two frames 100ms apart match, for at most half a second. A modal still fading in or a panel still sliding is followed to its resting state before the closing "after" moment is taken. A page that never stops moving (a spinner, a carousel) costs that half second, not a wait timeout. An assertion's proof moment and the closing pass/fail moment settle the same way, so `assertPathIs()` passing the instant the URL changes doesn't leave a half-painted page as its proof.

The report tells the story in **key moments** — a beat's edges, each gesture, each proof, a failure — all of a page at rest. The frames sampled while waiting and settling are **in-between frames**: Prev/Next skip them, and Play shows them, so an animation can still be watched without cluttering the steps. A frame of the blank page a test starts on, before its first `visit()`, is never kept.

Recording never changes what a test does, but it does change how long it takes: a screenshot per poll, and up to half a second of settling at every beat boundary and every assertion. That pause is the one way recording can mask a defect. A test that deliberately races an animation — confirming a modal while it is still fading in, say — must keep both gestures inside one beat, with no assertion between them, or the settle will wait the animation out:

```php
// One beat: a boundary between the two clicks would let the modal finish fading in.
->beat('Delete the field and confirm', fn (Browser $b) => $b
    ->click('[data-action="delete-field"]')
    ->click('@confirm-delete'))
```

Settling follows a change that is already under way. It cannot know about one that hasn't started — a panel that only appears after a request comes back, say. If a beat has to close on that, end its body with an assertion that waits for it to be *visible*:

```php
->beat('Open the delete confirmation', fn (Browser $b) => $b
    ->click('[data-delete-url]')
    ->assertVisible('.modal.show'))
```

A wait on application state alone (`waitForExpression()` on a value a script sets before it animates anything into view) can pass while the page still looks exactly as it did.

## Combining a whole suite into one report

Set `TETRYON_SUITE_REPORT` and every recording-instrumented test in the process contributes to one combined report, written once at process shutdown:

```bash
TETRYON_SUITE_REPORT=1 vendor/bin/phpunit --testsuite Browser
```

By default it's written to `tests/Browser/Artifacts/suite-report`; override the path with `TETRYON_SUITE_REPORT_PATH`. The combined report lists every test with its pass/fail state behind its **Tests** button, and opens on the first failure if there is one.

To see one, open the [TodoMVC live demo](https://vusys.github.io/tetryon/demo/todomvc/): Tetryon's own TodoMVC suite, recorded in CI against ten frameworks. See [Watch it run](todomvc.md#watch-it-run).

Parallel runs (paratest, `php artisan test --parallel`) produce one report too. Each worker writes its images into the shared directory and its tests into `parts/<run>/<worker>.json`. As it exits it re-renders `index.html` from every part of the run so far, holding a lock, so the last worker to finish leaves the whole suite. A run is told apart from the last one by the paratest process its workers share, which needs `ext-posix`; without it, each worker writes its own report to `suite-report/worker-<N>/`.

An ordinary test run pays nothing for this — accumulation and rendering are both no-ops unless `TETRYON_SUITE_REPORT` is set, and a test that never calls `recording()` contributes nothing to it either way.

## What's in the report

- A header with the test's title, the pass/fail counts and a segmented progress bar.
- A list of every test, behind the **Tests** button, grouped by folder and then by class: `Tests\Browser\Auth\LoginFlowTest` sits under **Auth › Login flow**, below the namespace every test shares. Each group shows its test count, and any failures in red. A group opens when it holds a failure or the test on screen, and otherwise remembers whether you opened it. The filter matches titles and group names, and opens every group with a match.
- An outline beside the screenshot: every step, with the assertions it makes beneath it. Each is ticked and greyed as playback passes it, so none is missed. Click one to jump to it, or hover over an assertion for the exact `Browser` call (`assertSee("1 item left")`). The outline scrolls on its own, so the picture never moves. The **Steps** button (or S) hides it to give the picture the whole width.
- A timeline with one bar per beat. Each bar is as long as its step took and fills as playback moves through it, so a slow step looks slow. Click one to jump to that step. Bars match the colour beside their step in the outline: one colour per person when the test names them with `as()`, otherwise a gradient from the first step to the last.
- Subtitles under the picture: the step, and below it the gesture, what the test is waiting for, or the proof, on green once it passes and on red if it fails.
- A line at the foot of the outline, naming the Tetryon build that generated the report.
- The current moment's screenshot, as large as the window allows, with a ring around the element a gesture is acting on, and for an assertion a green ring around what it matched. The player zooms in on small targets; the **Zoom** button (or Z) turns that off.
- Player controls — Play/Pause, a 0.5×/1×/2×/4× speed selector, and Prev/Next between key moments (arrow keys, or Space or a click on the picture to toggle play). Playback includes the in-between frames, follows the real gaps between frames, clamped at both ends — long enough to read a new caption, and otherwise no more than a second and a half on a page where nothing was changing (the report says how much it skipped) — and flows from one test straight into the next, so pressing Play turns the whole suite into a watchable run instead of a screenshot wall. Pause and scrub anywhere at any point.
- A selector-attempts table on any moment where a gesture failed to resolve its target.
- For a failing test: links to its console log, network log, page HTML, and BiDi trace, plus the same plain-text failure report `tetryon doctor` and stderr print on failure — captured once and shared, not re-queried from the driver.

## Screenshot format

Screenshots are written as WebP when PHP's `ext-gd` is available (much smaller than PNG at report scale), falling back to PNG otherwise. Either way this is transparent — the report references whatever format got written. Each distinct image is written once, however many moments or tests show it.

Encoding happens in the background, not in the test. Each new screenshot is saved once as a PNG in a temporary spool, and a separate, lower-priority PHP process encodes it while the test carries on. So the gap between two frames is the time to take a screenshot, not to compress one, and a suite's recordings wait on disk rather than in memory. Writing the report waits for the encoder to finish, and encodes anything it missed itself.

The viewport's `device_pixel_ratio` (see [Configuration](configuration.md#viewport)) sets how sharp frames are: `2` matches a high-density screen, at four times the pixels to encode.

## Instrumenting once for many scenarios

Because `recording()`/`beat()` live directly on `Browser`, a shared base class (or a helper method returning `Browser`) can instrument its scenarios once and have every subclass benefit — see `tests/TodoMvc/TodoMvcTestCase.php` for a real example spanning ten framework apps.
