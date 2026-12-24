<?php

declare(strict_types=1);

namespace Vusys\Tetryon\Tests\Browser;

use Override;
use Vusys\Tetryon\Core\Config\Configuration;
use Vusys\Tetryon\Core\Support\Build;
use Vusys\Tetryon\Firefox\Exception\FirefoxBinaryNotFoundException;
use Vusys\Tetryon\Firefox\FirefoxBinary;
use Vusys\Tetryon\PHPUnit\BrowserTestCase;
use Vusys\Tetryon\PHPUnit\Report\Moment;
use Vusys\Tetryon\PHPUnit\Report\ReportManifest;
use Vusys\Tetryon\PHPUnit\Report\ReportRenderer;
use Vusys\Tetryon\PHPUnit\Report\TestRecording;
use Vusys\Tetryon\Tests\Support\StaticSiteServer;

/**
 * The report's player: a timeline whose bars are as long as their steps, a
 * step list to jump by, and a line saying what each frame shows.
 */
final class ReportPlayerTest extends BrowserTestCase
{
    private ?StaticSiteServer $server = null;

    private string $reportPath = '';

    #[Override]
    protected function setUp(): void
    {
        try {
            new FirefoxBinary()->locate(getenv('TETRYON_FIREFOX_BINARY') ?: null);
        } catch (FirefoxBinaryNotFoundException) {
            self::markTestSkipped('Firefox is not installed; skipping report player test.');
        }

        $this->reportPath = sys_get_temp_dir().'/tetryon-player-'.bin2hex(random_bytes(4));
        mkdir($this->reportPath);

        $moments = [
            new Moment('', 'Open the page', 1, 0, 0, atMs: 0, step: 'Open the page'),
            new Moment('', 'Open the page', 1, 0, 0, atMs: 2000, key: false, step: 'Open the page', action: 'Waiting until "Ready" is shown', waiting: true),
            new Moment('', '"Ready" is shown', 1, 1, 0, verified: true, assertions: ['assertSee("Ready")'], atMs: 8000, overlay: ['proof' => true, 'x' => 10, 'y' => 10, 'w' => 25, 'h' => 10, 'vw' => 100, 'vh' => 100], step: 'Open the page'),
            new Moment('', 'Save', 2, 1, 0, atMs: 9000, step: 'Save'),
            new Moment('', 'Save', 2, 1, 0, atMs: 9500, step: 'Save', action: 'Click “Save”'),
            new Moment('', '"Saved" is shown', 2, 2, 0, verified: true, assertions: ['assertSee("Saved")'], atMs: 9900, overlay: ['proof' => true, 'note' => 'Address: /<saved>'], step: 'Save'),
            new Moment('', 'Passed', 2, 2, 0, outcome: 'passed', atMs: 10000, step: 'Save'),
        ];
        $manifest = ReportManifest::build([new TestRecording('A::test', 'A', true, $moments)], [array_fill(0, 7, 'a.png')], [null]);
        file_put_contents($this->reportPath.'/index.html', ReportRenderer::renderHtml($manifest));

        $this->server = StaticSiteServer::start($this->reportPath);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->server?->stop();
        array_map(unlink(...), glob($this->reportPath.'/*') ?: []);
        @rmdir($this->reportPath);
    }

    #[Override]
    protected function browserConfiguration(): Configuration
    {
        return new Configuration(baseUrl: $this->server instanceof StaticSiteServer ? $this->server->baseUrl : 'http://127.0.0.1:8000');
    }

    public function test_bars_are_as_long_as_their_steps_and_fill_as_the_story_moves(): void
    {
        $this->browser()->visit('/index.html')
            ->assertExpressionEquals("Array.from(document.querySelectorAll('#timeline button'), (b) => b.style.flexGrow).join(',')", '9000,1000')
            ->assertExpressionEquals($this->fills(), '0%,0%')
            ->assertExpressionEquals("Array.from(document.querySelectorAll('#timeline button'), (e) => e.style.getPropertyValue('--actor')).join()", 'oklch(0.6 0.15 305),oklch(0.6 0.15 180)')
            ->assertExpressionEquals("Array.from(document.querySelectorAll('#steps .rail'), (e) => e.style.getPropertyValue('--actor')).join()", 'oklch(0.6 0.15 305),oklch(0.6 0.15 180)')
            ->click('#steps [data-step="1"]')
            ->assertExpressionEquals($this->fills(), '100%,0%')
            ->press('Next moment')
            ->assertExpressionEquals($this->fills(), '100%,50%')
            ->assertExpressionEquals("document.getElementById('step-title').textContent", 'Save')
            ->assertExpressionEquals("document.getElementById('action').textContent", 'Click “Save”')
            ->assertSee('0.5s / 1.0s')
            ->assertSee('step 2 of 2')
            ->click('#timeline [data-step="0"]')
            ->assertExpressionEquals($this->fills(), '0%,0%');
    }

    public function test_playing_shows_the_waits_and_reaches_the_end(): void
    {
        $this->browser()->visit('/index.html')
            ->click('#play')
            ->waitForText('Waiting until "Ready" is shown')
            ->waitForExpression("document.getElementById('action').textContent === 'Passed'", 15_000)
            ->assertExpressionEquals($this->fills(), '100%,100%')
            ->assertExpressionEquals("document.querySelectorAll('#steps .step.is-done').length", 2);
    }

    public function test_a_proof_is_ringed_or_noted_over_the_frame(): void
    {
        $this->browser()->visit('/index.html')
            ->press('Next moment')
            ->assertExpressionEquals("document.querySelector('#overlay .gesture-ring.is-proof').style.width", '25%')
            ->click('#steps [data-moment-index="5"]')
            ->assertExpressionEquals("document.getElementById('overlay').textContent", 'Address: /<saved>')
            ->press('Next moment')
            ->assertExpressionEquals("document.getElementById('overlay').innerHTML", '');
    }

    public function test_play_restarts_a_finished_test(): void
    {
        $this->browser()->visit('/index.html')
            ->click('#steps [data-step="1"]')
            ->press('Next moment')->press('Next moment')->press('Next moment')
            ->assertExpressionEquals("document.getElementById('action').textContent", 'Passed')
            ->click('#play')
            ->waitForExpression("document.getElementById('step-title').textContent === 'Open the page'")
            ->assertExpressionEquals("document.getElementById('play').getAttribute('aria-pressed')", 'true');
    }

    public function test_every_assertion_is_listed_from_the_start_and_ticked_off_as_it_is_met(): void
    {
        $classes = "Array.from(document.querySelectorAll('.assertion'), (b) => b.className.replace('assertion', '').trim()).join(',')";

        $this->browser()->visit('/index.html')
            ->assertSee('0 of 2 assertions met')
            ->assertSee('"Saved" is shown')
            ->assertExpressionEquals($classes, ',')
            ->press('Next moment')
            ->assertExpressionEquals($classes, 'is-current is-done,')
            ->press('Next moment')
            ->assertExpressionEquals($classes, 'is-done,')
            ->assertSee('1 of 2 assertions met')
            ->click('#steps [data-moment-index="5"]')
            ->assertExpressionEquals($classes, 'is-done,is-current is-done')
            ->assertExpressionEquals($this->fills(), '100%,90%');
    }

    public function test_a_long_test_scrolls_its_steps_and_never_the_picture(): void
    {
        $moments = [];
        foreach (range(1, 40) as $step) {
            foreach (range(1, 3) as $proof) {
                $moments[] = new Moment('', "\"A fairly long piece of text number {$step}.{$proof}\" is shown", $step, 0, 0, verified: true, assertions: ['assertSee()'], atMs: $step * 1000 + $proof, step: "Step {$step} has a label long enough to wrap");
            }
        }
        $manifest = ReportManifest::build([new TestRecording('A::test', str_repeat('A title too long for one line ', 20), true, $moments)], [array_fill(0, 120, 'a.png')], [null]);
        file_put_contents($this->reportPath.'/index.html', ReportRenderer::renderHtml($manifest));

        $scrollers = "Array.from(document.querySelectorAll('main, main *')).filter((e) => e.scrollHeight > e.clientHeight && getComputedStyle(e).overflowY === 'auto').map((e) => e.id).join()";
        $this->browser()->visit('/index.html')
            ->assertExpressionEquals($scrollers, 'outline')
            ->assertExpression('document.documentElement.scrollWidth <= innerWidth && document.documentElement.scrollHeight <= innerHeight')
            ->assertExpression("document.getElementById('outline').scrollWidth <= document.getElementById('outline').clientWidth")
            ->assertExpression("document.getElementById('test-title').getBoundingClientRect().height < 40")
            ->assertExpression("document.getElementById('generator').getBoundingClientRect().height > 30")
            ->click('#timeline [data-step="38"]')
            ->assertExpression("document.getElementById('outline').scrollTop > 0")
            ->assertExpression("document.querySelector('#outline h2').getBoundingClientRect().top === document.getElementById('outline').getBoundingClientRect().top")
            ->assertExpression("document.getElementById('play').getBoundingClientRect().bottom <= innerHeight");
    }

    public function test_the_picture_grows_when_the_steps_are_hidden_and_plays_when_clicked(): void
    {
        $this->browser()->visit('/index.html')
            ->assertVisible('#start')
            ->click('#steps-toggle')
            ->assertExpression("document.getElementById('player').getBoundingClientRect().width === innerWidth")
            ->click('#stage')
            ->assertExpressionEquals("document.getElementById('play').getAttribute('aria-pressed')", 'true')
            ->assertExpressionEquals("document.getElementById('start').hidden", true);
    }

    public function test_a_small_target_is_zoomed_in_on_until_zoom_is_turned_off(): void
    {
        $zoom = "getComputedStyle(document.getElementById('camera')).getPropertyValue('--zoom')";

        $this->browser()->visit('/index.html')
            ->assertExpressionEquals($zoom, '1')
            ->click('#next')
            ->assertExpressionEquals($zoom, '2')
            ->click('#zoom')
            ->assertExpressionEquals($zoom, '1');
    }

    public function test_people_are_named_and_a_claim_is_shown_without_its_code(): void
    {
        $moments = [
            new Moment('', 'Send it', 1, 0, 0, atMs: 0, step: 'Send it', actor: 'Customer'),
            new Moment('', 'Send it', 1, 1, 0, atMs: 500, step: 'Send it', actor: 'Customer'),
            new Moment('', 'Answer it', 2, 1, 0, atMs: 900, step: 'Answer it', actor: 'Reviewer'),
            new Moment('', 'It is <saved>', 2, 2, 0, verified: true, assertions: ['assertTrue($saved)'], atMs: 1200, overlay: ['proof' => true, 'claim' => 'It is <saved>', 'checks' => 1], step: 'Answer it', actor: 'Reviewer'),
        ];
        $manifest = ReportManifest::build([new TestRecording('A::test', 'A', true, $moments)], [array_fill(0, 4, 'a.png')], [null]);
        file_put_contents($this->reportPath.'/index.html', ReportRenderer::renderHtml($manifest));

        $this->browser()->visit('/index.html')
            ->assertExpressionEquals("[...document.querySelectorAll('#outline .actor')].map(a => a.textContent).join()", 'Customer,Reviewer')
            ->click('.assertion')
            ->assertExpressionEquals("document.querySelector('#step-title').textContent", 'ReviewerAnswer it')
            ->assertExpressionEquals("document.querySelector('.claim-text').textContent", 'It is <saved>')
            ->assertDontSee('assertTrue')
            ->assertSee('1 assertion passed');
    }

    public function test_the_footer_names_the_build_at_the_bottom_of_the_viewport(): void
    {
        $this->browser()->visit('/index.html')
            ->assertSee('Generated by Tetryon '.Build::describe())
            ->assertExpression("Math.abs(document.getElementById('generator').getBoundingClientRect().bottom - innerHeight) < 1");
    }

    private function fills(): string
    {
        return "Array.from(document.querySelectorAll('#timeline .fill'), (f) => f.style.width).join(',')";
    }
}
