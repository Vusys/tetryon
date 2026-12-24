<?php

declare(strict_types=1);

namespace Vusys\Tetryon\PHPUnit\Report;

use Throwable;
use Vusys\Tetryon\Core\Config\Configuration;
use Vusys\Tetryon\Core\Diagnostics\ArtifactBag;
use Vusys\Tetryon\Core\Diagnostics\FailureReport;
use Vusys\Tetryon\Core\Support\Build;
use Vusys\Tetryon\Core\Support\ImageEncoder;
use Vusys\Tetryon\Core\Support\Slug;
use Vusys\Tetryon\PHPUnit\FailureArtifacts;
use Vusys\Tetryon\PHPUnit\Report\Exception\ReportException;

/**
 * Renders a list of {@see TestRecording}s into a browsable HTML report: one
 * `index.html`, a `screenshots/` directory of WebP/PNG frames (one file per
 * distinct image, however many moments show it), and — for
 * failing tests — a `diagnostics/` directory of the same files
 * {@see FailureArtifacts} writes on failure. Used for the combined
 * whole-suite report ({@see SuiteReport::render()}, many recordings), though
 * nothing stops a caller from rendering a single recording on its own.
 *
 * Never throws — a bad output path or an unreadable screenshot is reported
 * through a null return, matching the rest of this feature's "recording must
 * never be why a test fails" philosophy.
 */
final class ReportRenderer
{
    /**
     * @param  list<TestRecording>  $recordings
     */
    public static function render(array $recordings, string $outputDirectory, Configuration $configuration): ?string
    {
        try {
            return self::renderOrThrow($recordings, $outputDirectory, $configuration);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * One parallel worker's share of a suite report (#193). Its images and
     * diagnostics go into the shared output directory, where they're named by
     * content or by test so workers never collide, and its manifest entries go
     * to `parts/<run>/<worker>.json`. Then, holding a lock, it renders
     * `index.html` from every part of the run so far, so the last worker to
     * finish writes the whole suite.
     *
     * @param  list<TestRecording>  $recordings
     */
    public static function renderPart(array $recordings, string $outputDirectory, Configuration $configuration, string $runId, string $worker): ?string
    {
        try {
            return self::renderPartOrThrow($recordings, $outputDirectory, $configuration, $runId, $worker);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    public static function renderHtml(array $manifest): string
    {
        $manifest['generator'] = ['build' => Build::describe(), 'at' => date(DATE_ATOM)];
        $json = json_encode($manifest, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return str_replace('__TETRYON_REPORT_DATA__', $json, self::template());
    }

    /**
     * @param  list<TestRecording>  $recordings
     */
    private static function renderOrThrow(array $recordings, string $outputDirectory, Configuration $configuration): string
    {
        if ($recordings === []) {
            throw new ReportException('Nothing was recorded — no test called recording().');
        }

        $outputDirectory = rtrim($outputDirectory, '/');
        [$screenshotPaths, $diagnosticsDirs, $diagnosticsReports] = self::writeAssets($recordings, $outputDirectory, $configuration);

        // Images are named by content, so a re-render into the same
        // directory would otherwise keep every frame of every earlier run.
        self::pruneScreenshots($outputDirectory, array_merge(...$screenshotPaths));

        $manifest = ReportManifest::build($recordings, $screenshotPaths, $diagnosticsDirs, $diagnosticsReports);

        $indexPath = "{$outputDirectory}/index.html";
        file_put_contents($indexPath, self::renderHtml($manifest));

        return $indexPath;
    }

    /**
     * @param  list<TestRecording>  $recordings
     */
    private static function renderPartOrThrow(array $recordings, string $outputDirectory, Configuration $configuration, string $runId, string $worker): string
    {
        if ($recordings === []) {
            throw new ReportException('Nothing was recorded — no test called recording().');
        }

        $outputDirectory = rtrim($outputDirectory, '/');
        $runDirectory = "{$outputDirectory}/parts/{$runId}";
        self::ensureDirectory($runDirectory);

        [$screenshotPaths, $diagnosticsDirs, $diagnosticsReports] = self::writeAssets($recordings, $outputDirectory, $configuration);
        $part = ReportManifest::build($recordings, $screenshotPaths, $diagnosticsDirs, $diagnosticsReports);
        file_put_contents("{$runDirectory}/{$worker}.json", json_encode($part['tests'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $lock = fopen("{$outputDirectory}/parts/.lock", 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new ReportException('Could not lock the suite report for a combined render.');
        }

        try {
            $tests = [];
            $parts = glob("{$runDirectory}/*.json") ?: [];
            natsort($parts);
            foreach ($parts as $file) {
                $decoded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                foreach (is_array($decoded) ? $decoded : [] as $test) {
                    if (is_array($test)) {
                        $tests[] = $test;
                    }
                }
            }

            /** @var list<array<string, mixed>> $tests */
            $manifest = ReportManifest::combine($tests);

            // Another worker may still be writing images it hasn't listed yet,
            // so only images older than this run are fair game.
            $referenced = [];
            foreach ($manifest['tests'] as $test) {
                foreach (is_array($test['moments'] ?? null) ? $test['moments'] : [] as $moment) {
                    if (is_array($moment) && is_string($moment['src'] ?? null)) {
                        $referenced[] = $moment['src'];
                    }
                }
            }
            self::pruneScreenshots($outputDirectory, $referenced, (int) filemtime($runDirectory));

            // Parts left behind by earlier runs.
            foreach (glob("{$outputDirectory}/parts/*", GLOB_ONLYDIR) ?: [] as $directory) {
                if ($directory !== $runDirectory && (int) filemtime($directory) < (int) filemtime($runDirectory)) {
                    array_map(unlink(...), glob("{$directory}/*") ?: []);
                    @rmdir($directory);
                }
            }

            $indexPath = "{$outputDirectory}/index.html";
            file_put_contents($indexPath, self::renderHtml($manifest));

            return $indexPath;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Write each recording's images and failure diagnostics into the report
     * directory.
     *
     * @param  list<TestRecording>  $recordings
     * @return array{list<list<string>>, list<string|null>, list<string|null>}
     */
    private static function writeAssets(array $recordings, string $outputDirectory, Configuration $configuration): array
    {
        self::ensureDirectory("{$outputDirectory}/screenshots");

        $screenshotPaths = [];
        $diagnosticsDirs = [];
        $diagnosticsReports = [];

        $spool = FrameSpool::shared();
        foreach ($recordings as $recording) {
            $slug = Slug::forTestId($recording->testId);

            $paths = [];
            foreach ($recording->moments as $moment) {
                // Named by content: a frame the page sat on for five moments
                // — or that five tests all opened on — is written once.
                $encoded = $spool->owns($moment->screenshot) ? $spool->encoded($moment->screenshot) : ImageEncoder::encode($moment->screenshot);
                $relative = sprintf('screenshots/%s.%s', md5($encoded->bytes), $encoded->extension);
                if (! is_file("{$outputDirectory}/{$relative}")) {
                    file_put_contents("{$outputDirectory}/{$relative}", $encoded->bytes);
                } else {
                    // Reused from an earlier run: mark it current, so a parallel
                    // worker's prune (#193) doesn't take it as stale.
                    @touch("{$outputDirectory}/{$relative}");
                }
                $paths[] = $relative;
            }
            $screenshotPaths[] = $paths;

            if ($recording->diagnostics instanceof ArtifactBag) {
                $relativeDir = "diagnostics/{$slug}";
                $directory = "{$outputDirectory}/{$relativeDir}";
                self::ensureDirectory($directory);
                FailureArtifacts::write($recording->diagnostics, $directory, $configuration);
                $diagnosticsDirs[] = $relativeDir;
                $diagnosticsReports[] = FailureReport::render($recording->diagnostics, self::diagnosticsPaths($recording->diagnostics, $directory));
            } else {
                $diagnosticsDirs[] = null;
                $diagnosticsReports[] = null;
            }
        }

        return [$screenshotPaths, $diagnosticsDirs, $diagnosticsReports];
    }

    /**
     * Delete images no test refers to; with $olderThan, only those last
     * written before it.
     *
     * @param  list<string>  $referenced  relative paths, e.g. "screenshots/ab12.webp"
     */
    private static function pruneScreenshots(string $outputDirectory, array $referenced, ?int $olderThan = null): void
    {
        $current = array_flip($referenced);
        foreach (glob("{$outputDirectory}/screenshots/*") ?: [] as $file) {
            if (isset($current['screenshots/'.basename($file)])) {
                continue;
            }
            if ($olderThan === null || (int) filemtime($file) < $olderThan) {
                @unlink($file);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private static function diagnosticsPaths(ArtifactBag $bag, string $directory): array
    {
        $paths = [];
        if ($bag->screenshotPng !== null) {
            $paths['Screenshot'] = "{$directory}/screenshot.png";
        }
        if ($bag->html !== null) {
            $paths['HTML'] = "{$directory}/page.html";
        }
        $paths['Console'] = "{$directory}/console.log";
        $paths['Network'] = "{$directory}/network.log";
        $paths['Trace'] = "{$directory}/trace.log";

        return $paths;
    }

    private static function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0o777, true) && ! is_dir($directory)) {
            throw new ReportException("Could not create the report directory \"{$directory}\".");
        }
    }

    private static function template(): string
    {
        return <<<'HTML_WRAP'
        <!doctype html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Tetryon report</title>
        <style>
        :root {
            --paper: #f8fafc;
            --panel: #ffffff;
            --ink: #0f172a;
            --muted: #64748b;
            --border: #e2e8f0;
            --accent: #3b82f6;
            --accent-light: #dbeafe;
            --passed: #16a34a;
            --passed-bg: #dcfce7;
            --failed: #dc2626;
            --failed-bg: #fee2e2;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --paper: #0b1220;
                --panel: #131c2e;
                --ink: #e2e8f0;
                --muted: #94a3b8;
                --border: #253044;
                --accent: #60a5fa;
                --accent-light: #1e3a5f;
                --passed: #4ade80;
                --passed-bg: #14532d;
                --failed: #f87171;
                --failed-bg: #5b1a1a;
            }
        }
        * { box-sizing: border-box; }
        body {
            display: flex;
            flex-direction: column;
            min-height: 100vh;
            margin: 0;
            background: var(--paper);
            color: var(--ink);
            font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
        }
        header {
            display: flex;
            align-items: center;
            gap: 16px;
            padding: 14px 20px;
            background: var(--panel);
            border-bottom: 1px solid var(--border);
        }
        header h1 { font-size: 16px; margin: 0; }
        #summary { display: flex; align-items: center; gap: 10px; margin-left: auto; }
        .summary-count { font-variant-numeric: tabular-nums; color: var(--muted); font-size: 13px; white-space: nowrap; }
        .summary-bar { display: flex; gap: 2px; width: 160px; height: 6px; }
        .summary-seg { flex: 1; border-radius: 2px; background: var(--border); }
        .summary-seg.is-passed { background: var(--passed); }
        .summary-seg.is-failed { background: var(--failed); }
        #layout { display: flex; flex: 1; }
        #sidebar { width: 280px; border-right: 1px solid var(--border); background: var(--panel); flex-shrink: 0; }
        #filter { width: 100%; padding: 10px 12px; border: none; border-bottom: 1px solid var(--border); background: transparent; color: var(--ink); font: inherit; outline: none; }
        #sidebar-inner { position: sticky; top: 0; }
        .sidebar-list { overflow-y: auto; max-height: calc(100vh - 85px); }
        .sidebar-row {
            display: flex;
            align-items: center;
            gap: 8px;
            width: 100%;
            padding: 9px 12px 9px calc(12px + var(--depth, 0) * 14px);
            border: none;
            border-bottom: 1px solid var(--border);
            background: transparent;
            color: var(--ink);
            font: inherit;
            text-align: left;
            cursor: pointer;
        }
        .sidebar-group > summary {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 12px 8px calc(12px + var(--depth, 0) * 14px);
            border-bottom: 1px solid var(--border);
            font-weight: 600;
            list-style: none;
            cursor: pointer;
            user-select: none;
        }
        .sidebar-group > summary:hover { background: var(--paper); }
        .sidebar-group > summary::before { content: '▸'; color: var(--muted); width: 10px; }
        .sidebar-group[open] > summary::before { content: '▾'; }
        .sidebar-group > summary::-webkit-details-marker { display: none; }
        .sidebar-group.depth-0 > summary { background: var(--paper); font-size: 12px; text-transform: uppercase; letter-spacing: 0.04em; }
        .sidebar-group .group-name { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .sidebar-group .group-count { flex-shrink: 0; color: var(--muted); font-size: 12px; font-weight: 400; text-transform: none; }
        .sidebar-group .group-count .is-failed { color: var(--failed); font-weight: 700; }
        .sidebar-row:hover { background: var(--paper); }
        .sidebar-row.is-selected { background: var(--accent-light); }
        .sidebar-row .badge { flex-shrink: 0; font-weight: 700; }
        .sidebar-row.is-passed .badge { color: var(--passed); }
        .sidebar-row.is-failed .badge { color: var(--failed); }
        .sidebar-row .row-title { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .sidebar-row .row-steps { flex-shrink: 0; color: var(--muted); font-size: 12px; }
        main { flex: 1; padding: 20px; min-width: 0; }
        #test-title { margin: 0 0 2px; font-size: 22px; line-height: 1.3; }
        #test-meta { color: var(--muted); font-size: 13px; margin-bottom: 16px; }
        #stage-wrap { background: var(--panel); border: 1px solid var(--border); border-radius: 8px; overflow: hidden; }
        #caption { flex: 1; min-width: 0; line-height: 1.6; }
        #step-title { font-weight: 600; }
        #action { min-height: 1.5em; color: var(--muted); font-size: 14px; line-height: 1.5; overflow-wrap: anywhere; }
        #action.is-verified { color: var(--ink); }
        #action.is-passed { color: var(--passed); font-weight: 600; }
        #action.is-failed { color: var(--failed); font-weight: 600; }
        #action .verified-badge { color: var(--passed); margin-right: 6px; }
        #action .wait-badge { display: inline-block; width: 10px; height: 10px; margin-right: 8px; border: 2px solid var(--accent); border-top-color: transparent; border-radius: 50%; animation: wait-spin 900ms linear infinite; }
        @keyframes wait-spin { to { transform: rotate(360deg); } }
        /* The outline is as tall as the test is long; the player stays put while the page scrolls. */
        #theatre { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 20px; align-items: start; }
        #stage-wrap { position: sticky; top: 12px; }
        @media (max-width: 1100px) { #theatre { grid-template-columns: minmax(0, 1fr); } #stage-wrap { position: static; } }
        #timeline { display: flex; gap: min(3px, 0.3%); padding: 12px 16px 0; }
        #timeline button { flex-basis: 0; min-width: 0; overflow: hidden; padding: 0; border: none; background: none; color: var(--muted); font: inherit; font-size: 12px; text-align: left; cursor: pointer; }
        #timeline .track { display: block; height: 8px; border-radius: 4px; background: var(--border); overflow: hidden; }
        #timeline .fill { display: block; width: 0; height: 100%; background: var(--accent); }
        #timeline .is-failed .fill { background: var(--failed); }
        #outline { padding: 12px 8px; background: var(--panel); border: 1px solid var(--border); border-radius: 8px; }
        #outline h2 { display: flex; justify-content: space-between; margin: 0 0 8px; padding: 0 8px; font-size: 15px; }
        #assertion-count { color: var(--muted); font-size: 13px; font-weight: 400; }
        #outline ol, #outline ul { margin: 0; padding: 0; list-style: none; }
        #outline li { scroll-margin: 80px 0; }
        #outline button { display: flex; gap: 8px; width: 100%; border: none; border-radius: 6px; background: none; color: var(--ink); font: inherit; text-align: left; cursor: pointer; }
        #outline button:hover { background: var(--paper); }
        #outline .mark { flex-shrink: 0; width: 1.4em; color: var(--muted); text-align: center; }
        #outline .label { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        #outline .step { padding: 7px 8px; font-weight: 600; }
        #outline .took { flex-shrink: 0; color: var(--muted); font-size: 12px; font-weight: 400; line-height: 23px; font-variant-numeric: tabular-nums; }
        #outline ul { margin: 0 0 8px 18px; }
        #outline .assertion { padding: 4px 8px; font-size: 14px; }
        #outline .is-done { color: var(--muted); }
        #outline .is-done .mark { color: var(--passed); }
        #outline .is-failed, #outline .is-failed .mark { color: var(--failed); }
        #outline .is-current { background: var(--accent-light); color: var(--ink); }
        #generator { position: sticky; bottom: 0; z-index: 1; background: var(--panel); padding: 8px 16px; border-top: 1px solid var(--border); color: var(--muted); font-size: 12px; }
        #step-meta { flex-shrink: 0; color: var(--muted); font-size: 13px; line-height: 1.6; text-align: right; font-variant-numeric: tabular-nums; }
        #step-time { color: var(--ink); }
        #stage { display: flex; justify-content: center; background: var(--paper); border-bottom: 1px solid var(--border); }
        #stage-frame { position: relative; display: inline-block; line-height: 0; overflow: hidden; background-size: 100% 100%; }
        #stage img { max-width: 100%; max-height: max(260px, calc(100vh - 340px)); display: block; }
        #stage img.is-fading { animation: frame-in 180ms ease-out; }
        @keyframes frame-in { from { opacity: 0; } to { opacity: 1; } }
        #overlay { position: absolute; inset: 0; pointer-events: none; line-height: 1.3; }
        .gesture-ring { position: absolute; border: 2px solid var(--accent); border-radius: 6px; box-shadow: 0 0 0 4px color-mix(in srgb, var(--accent) 30%, transparent); animation: ring-in 320ms ease-out; }
        .gesture-ring.is-proof { border: none; border-radius: 2px; outline: 3px solid var(--passed); outline-offset: 3px; box-shadow: 0 0 0 7px color-mix(in srgb, var(--passed) 25%, transparent); }
        .proof-note { position: absolute; top: 12px; left: 50%; max-width: 90%; padding: 6px 14px; overflow: hidden; transform: translateX(-50%); background: #fff; color: #0f172a; border: 2px solid var(--passed); border-radius: 6px; box-shadow: 0 8px 24px rgba(15, 23, 42, 0.25); font-size: 14px; text-overflow: ellipsis; white-space: nowrap; }
        @keyframes ring-in { from { transform: scale(1.35); opacity: 0; } to { transform: scale(1); opacity: 1; } }
        .gesture-options { position: absolute; margin: 4px 0 0; padding: 4px 0; list-style: none; min-width: 140px; max-height: 60%; overflow: hidden; background: #fff; color: #0f172a; border: 1px solid #94a3b8; border-radius: 6px; box-shadow: 0 8px 24px rgba(15, 23, 42, 0.25); font-size: 13px; }
        .gesture-options li { padding: 3px 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .gesture-options li.is-selected { background: #3b82f6; color: #fff; }
        #nav { display: flex; align-items: flex-start; gap: 16px; min-height: 92px; padding: 12px 16px; }
        #nav button, #nav select {
            padding: 6px 14px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--panel);
            color: var(--ink);
            font: inherit;
            cursor: pointer;
        }
        #nav button:disabled { opacity: 0.4; cursor: default; }
        #nav #prev, #nav #next { width: 36px; height: 36px; padding: 0; }
        #nav #speed { height: 36px; }
        #nav #play { display: grid; place-items: center; width: 56px; height: 36px; padding: 0; border-color: var(--accent); background: var(--accent); color: var(--panel); }
        #play svg { width: 16px; height: 16px; fill: currentColor; }
        #play .pause, #play[aria-pressed="true"] .play { display: none; }
        #play[aria-pressed="true"] .pause { display: block; }
        #nav-controls { display: flex; flex-shrink: 0; align-items: center; gap: 6px; }
        @media (max-width: 700px) { #nav { flex-wrap: wrap; } #caption { flex-basis: 100%; order: -1; } }
        @media (prefers-reduced-motion: reduce) { #stage img.is-fading, .gesture-ring, #action .wait-badge { animation: none; } }
        #trace, #diagnostics { margin-top: 16px; background: var(--panel); border: 1px solid var(--border); border-radius: 8px; padding: 14px 16px; }
        #trace h2, #diagnostics h2 { font-size: 13px; text-transform: uppercase; letter-spacing: 0.04em; color: var(--muted); margin: 0 0 10px; }
        #trace table { width: 100%; border-collapse: collapse; font-size: 13px; }
        #trace td { padding: 4px 0; border-bottom: 1px solid var(--border); }
        #trace td:last-child { text-align: right; color: var(--muted); white-space: nowrap; }
        #diagnostics ul { list-style: none; margin: 0 0 10px; padding: 0; display: flex; gap: 14px; flex-wrap: wrap; }
        #diagnostics a { color: var(--accent); text-decoration: none; }
        #diagnostics a:hover { text-decoration: underline; }
        #diagnostics pre { white-space: pre-wrap; font-size: 12px; color: var(--muted); margin: 0; }
        [hidden] { display: none !important; }
        </style>
        </head>
        <body>
        <header>
            <h1>Tetryon report</h1>
            <div id="summary" hidden></div>
        </header>
        <div id="layout">
            <nav id="sidebar" hidden>
                <div id="sidebar-inner">
                    <input id="filter" type="text" placeholder="Filter tests…">
                    <div class="sidebar-list"></div>
                </div>
            </nav>
            <main>
                <h2 id="test-title"></h2>
                <div id="test-meta"></div>
                <div id="theatre">
                <div id="stage-wrap">
                    <div id="stage"><div id="stage-frame"><img id="stage-img" alt=""><div id="overlay"></div></div></div>
                    <div id="timeline" role="group" aria-label="Timeline"></div>
                    <div id="nav">
                        <div id="nav-controls">
                            <button id="prev" type="button" aria-label="Previous moment" title="Previous moment (←)">&larr;</button>
                            <button id="play" type="button" aria-label="Play" title="Play or pause (Space)" aria-pressed="false">
                                <svg class="play" viewBox="0 0 16 16" aria-hidden="true"><path d="M4 2l10 6-10 6z"/></svg>
                                <svg class="pause" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 2h4v12H3zM9 2h4v12H9z"/></svg>
                            </button>
                            <button id="next" type="button" aria-label="Next moment" title="Next moment (→)">&rarr;</button>
                        </div>
                        <div id="caption"><div id="step-title"></div><div id="action"></div></div>
                        <div id="step-meta"><div id="step-time"></div><div id="step-count"></div></div>
                        <select id="speed" aria-label="Playback speed">
                            <option value="0.5">0.5&times;</option>
                            <option value="1" selected>1&times;</option>
                            <option value="2">2&times;</option>
                            <option value="4">4&times;</option>
                        </select>
                    </div>
                </div>
                <section id="outline" aria-label="Steps and assertions">
                    <h2>Steps <span id="assertion-count"></span></h2>
                    <ol id="steps"></ol>
                </section>
                </div>
                <div id="trace" hidden></div>
                <div id="diagnostics" hidden></div>
            </main>
        </div>
        <footer id="generator"></footer>
        <script type="application/json" id="tetryon-report-data">__TETRYON_REPORT_DATA__</script>
        <script>
        (function () {
            'use strict';

            var data = JSON.parse(document.getElementById('tetryon-report-data').textContent);
            var state = { testIndex: 0, momentIndex: 0 };
            // Playback paces itself on the real gap between moments, clamped:
            // long enough to read a new caption, never so long that a slow
            // step turns into dead air.
            var MIN_FRAME_MS = 250;
            var MIN_CAPTION_MS = 900;
            var MIN_GESTURE_MS = 600;
            var MAX_HOLD_MS = 1500;
            // A caption stays up long enough to be read, however little happened.
            var READ_MS_PER_CHARACTER = 40;
            var MAX_CAPTION_MS = 3500;
            var playTimer = null;
            var playing = false;
            var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            var playSpeed = 1;

            var els = {
                summary: document.getElementById('summary'),
                sidebar: document.getElementById('sidebar'),
                sidebarList: document.querySelector('#sidebar .sidebar-list'),
                filter: document.getElementById('filter'),
                testTitle: document.getElementById('test-title'),
                testMeta: document.getElementById('test-meta'),
                stepTitle: document.getElementById('step-title'),
                action: document.getElementById('action'),
                steps: document.getElementById('steps'),
                timeline: document.getElementById('timeline'),
                generator: document.getElementById('generator'),
                stepTime: document.getElementById('step-time'),
                stepCount: document.getElementById('step-count'),
                stageImg: document.getElementById('stage-img'),
                stageFrame: document.getElementById('stage-frame'),
                overlay: document.getElementById('overlay'),
                play: document.getElementById('play'),
                speed: document.getElementById('speed'),
                prev: document.getElementById('prev'),
                next: document.getElementById('next'),
                assertionCount: document.getElementById('assertion-count'),
                trace: document.getElementById('trace'),
                diagnostics: document.getElementById('diagnostics'),
            };

            function escapeHtml(text) {
                var div = document.createElement('div');
                div.textContent = text == null ? '' : String(text);
                // Quotes too: a data-set test id lands in an attribute.
                return div.innerHTML.replace(/"/g, '&quot;');
            }

            function steps(count) {
                return count + (count === 1 ? ' step' : ' steps');
            }

            function seconds(ms) {
                return (ms / 1000).toFixed(1) + 's';
            }

            // The line under the step's title: what this very frame shows.
            function actionText(moment) {
                if (moment.outcome || moment.verified) {
                    return moment.caption;
                }
                return moment.action || '';
            }

            function stepAt(test, moment) {
                return test.steps.findIndex(function (s) { return s.index === moment.stepIndex; });
            }

            // How far through its step a moment is, 0 to 1.
            function stepFraction(step, moment) {
                var length = step.endMs - step.startMs;
                return length > 0 ? Math.min(1, Math.max(0, (moment.atMs - step.startMs) / length)) : 1;
            }

            // The whole test at a glance: each step, and under it what it proves.
            // Both are ticked and greyed as playback passes them.
            function renderOutline(test) {
                els.steps.innerHTML = test.steps.map(function (s, i) {
                    var proofs = test.moments.map(function (m, at) {
                        if (m.stepIndex !== s.index || !m.assertions || !m.assertions.length) {
                            return '';
                        }
                        return '<li><button type="button" class="assertion" data-moment-index="' + at + '" title="' + escapeHtml(m.assertions.join('\n')) + '">'
                            + '<span class="mark"></span><span class="label">' + escapeHtml(m.caption) + '</span></button></li>';
                    }).join('');
                    return '<li><button type="button" class="step" data-step="' + i + '"><span class="mark"></span><span class="label">'
                        + escapeHtml(s.label) + '</span><span class="took">' + seconds(s.endMs - s.startMs) + '</span></button>'
                        + (proofs ? '<ul>' + proofs + '</ul>' : '') + '</li>';
                }).join('');
                // Each step's bar is as long as the step took, so a slow one looks slow.
                els.timeline.innerHTML = test.steps.map(function (s, i) {
                    var took = seconds(s.endMs - s.startMs);
                    return '<button type="button" data-step="' + i + '" class="' + (s.failed ? 'is-failed' : '') + '" style="flex-grow:' + Math.max(1, s.endMs - s.startMs)
                        + '" title="' + escapeHtml(s.label) + ' · ' + took + '" aria-label="' + escapeHtml(s.label) + ', ' + took + '">'
                        + '<span class="track"><span class="fill"></span></span></button>';
                }).join('');
            }

            function setFill(fill, fraction, overMs) {
                fill.style.transition = overMs ? 'width ' + overMs + 'ms linear' : 'none';
                fill.style.width = (fraction * 100) + '%';
            }

            // Fill the bars up to this moment and, while playing, keep the
            // current one moving towards the next for as long as this is held.
            function renderProgress() {
                var test = currentTest();
                var moment = test.moments[state.momentIndex];
                var current = stepAt(test, moment);
                els.timeline.querySelectorAll('button').forEach(function (button, i) {
                    button.classList.toggle('is-current', i === current);
                    var fill = button.querySelector('.fill');
                    setFill(fill, i < current ? 1 : (i > current ? 0 : stepFraction(test.steps[i], moment)), 0);
                    var next = test.moments[state.momentIndex + 1];
                    if (i === current && playing && next && !reducedMotion) {
                        void fill.offsetWidth;
                        setFill(fill, next.stepIndex === moment.stepIndex ? stepFraction(test.steps[i], next) : 1, holdMs(test, state.momentIndex));
                    }
                });
                els.steps.querySelectorAll('.step').forEach(function (button, i) {
                    var reached = i < current || (i === current && state.momentIndex === test.moments.length - 1);
                    mark(button, i === current, reached, reached && test.steps[i].failed, test.steps[i].index || '·');
                });
                var met = 0;
                var proofs = els.steps.querySelectorAll('.assertion');
                proofs.forEach(function (button) {
                    var index = Number(button.dataset.momentIndex);
                    var reached = index <= state.momentIndex;
                    var failed = reached && test.moments[index].outcome === 'failed';
                    met += reached && !failed ? 1 : 0;
                    mark(button, index === state.momentIndex, reached, failed, '○');
                });
                els.assertionCount.textContent = proofs.length ? met + ' of ' + proofs.length + ' assertions met' : '';
            }

            function mark(button, isCurrent, reached, failed, pending) {
                button.classList.toggle('is-current', isCurrent);
                button.classList.toggle('is-done', reached && !failed);
                button.classList.toggle('is-failed', failed);
                button.setAttribute('aria-current', isCurrent ? 'step' : 'false');
                button.querySelector('.mark').textContent = failed ? '✗' : (reached ? '✓' : pending);
            }

            // Keep the outline's current line on screen. Beside the pinned
            // player only: stacked below it, this would scroll the player away.
            function followOutline() {
                var current = els.steps.querySelector('.assertion.is-current') || els.steps.querySelector('.step.is-current');
                if (current && getComputedStyle(document.getElementById('stage-wrap')).position === 'sticky') {
                    current.parentElement.scrollIntoView({ block: 'nearest' });
                }
            }

            function selectStep(event) {
                var button = event.target.closest('[data-step]');
                if (!button) {
                    return;
                }
                stopPlaying();
                var step = currentTest().steps[Number(button.dataset.step)];
                state.momentIndex = currentTest().moments.findIndex(function (m) { return m.stepIndex === step.index; });
                renderMoment();
            }

            function currentTest() {
                return data.tests[state.testIndex];
            }

            function initialTestIndex() {
                var firstFailed = data.tests.findIndex(function (t) { return !t.passed; });
                return firstFailed === -1 ? 0 : firstFailed;
            }

            function renderSummary() {
                if (data.tests.length <= 1) {
                    return;
                }
                var s = data.summary;
                els.summary.hidden = false;
                var bar = data.tests.map(function (t) {
                    return '<span class="summary-seg ' + (t.passed ? 'is-passed' : 'is-failed') + '"></span>';
                }).join('');
                els.summary.innerHTML = '<span class="summary-count">' + s.passed + '/' + s.total + ' passed</span>'
                    + '<div class="summary-bar">' + bar + '</div>';
            }

            // Folder, then class: each prefix of a test's group is a
            // collapsible group, keyed by its path.
            var groupStats = {};
            var openGroups = {};

            function groupKeys(t) {
                return (t.group || []).map(function (_, d) { return t.group.slice(0, d + 1).join('/'); });
            }

            data.tests.forEach(function (t) {
                groupKeys(t).forEach(function (key) {
                    var stats = groupStats[key] || (groupStats[key] = { total: 0, failed: 0 });
                    stats.total++;
                    stats.failed += t.passed ? 0 : 1;
                });
            });

            function revealTest(t) {
                groupKeys(t).forEach(function (key) { openGroups[key] = true; });
            }

            function renderSidebar() {
                if (data.tests.length <= 1) {
                    return;
                }
                els.sidebar.hidden = false;
                var needle = els.filter.value.trim().toLowerCase();
                var html = '';
                var path = [];
                data.tests.forEach(function (t, i) {
                    var group = t.group || [];
                    if (needle && (group.join(' ') + ' ' + t.title).toLowerCase().indexOf(needle) === -1) {
                        return;
                    }
                    var same = 0;
                    while (same < path.length && same < group.length && path[same] === group[same]) {
                        same++;
                    }
                    html += '</details>'.repeat(path.length - same);
                    var keys = groupKeys(t);
                    for (var d = same; d < group.length; d++) {
                        var stats = groupStats[keys[d]];
                        html += '<details class="sidebar-group depth-' + d + '" data-group="' + escapeHtml(keys[d]) + '"'
                            + (needle || openGroups[keys[d]] ? ' open' : '') + '>'
                            + '<summary style="--depth:' + d + '"><span class="group-name">' + escapeHtml(group[d]) + '</span>'
                            + '<span class="group-count">' + (stats.failed ? '<span class="is-failed">' + stats.failed + ' ✗</span> · ' : '')
                            + stats.total + '</span></summary>';
                    }
                    path = group;
                    var cls = 'sidebar-row ' + (t.passed ? 'is-passed' : 'is-failed') + (i === state.testIndex ? ' is-selected' : '');
                    html += '<button type="button" class="' + cls + '" data-test-index="' + i + '" style="--depth:' + group.length + '" title="' + escapeHtml(t.id) + '">'
                        + '<span class="badge">' + (t.passed ? '✓' : '✗') + '</span>'
                        + '<span class="row-title">' + escapeHtml(t.title) + '</span>'
                        + '<span class="row-steps">' + steps(t.totalSteps) + '</span>'
                        + '</button>';
                });
                html += '</details>'.repeat(path.length);
                els.sidebarList.innerHTML = html;
                var selected = els.sidebarList.querySelector('.is-selected');
                if (selected) {
                    selected.scrollIntoView({ block: 'nearest' });
                }
            }

            function selectTest(index, keepPlaying) {
                if (!keepPlaying) {
                    stopPlaying();
                }
                revealTest(data.tests[index]);
                state.testIndex = index;
                state.momentIndex = 0;
                renderSidebar();
                renderTest();
            }

            function renderTest() {
                var test = currentTest();
                els.testTitle.textContent = test.title;
                els.testMeta.textContent = (test.group && test.group.length ? test.group.join(' › ') + ' · ' : '')
                    + (test.passed ? 'Passed' : 'Failed')
                    + (data.tests.length > 1 ? ' · test ' + test.index + ' of ' + test.total : '');

                renderOutline(test);

                renderMoment();
            }

            function renderMoment() {
                var test = currentTest();
                var moment = test.moments[state.momentIndex];

                if (els.stageImg.getAttribute('src') !== moment.src) {
                    // Crossfade: the outgoing frame stays behind as the
                    // background while the incoming one fades in over it.
                    var outgoing = els.stageImg.getAttribute('src');
                    els.stageFrame.style.backgroundImage = outgoing ? 'url("' + outgoing + '")' : '';
                    els.stageImg.src = moment.src;
                    els.stageImg.classList.remove('is-fading');
                    void els.stageImg.offsetWidth;
                    els.stageImg.classList.add('is-fading');
                }
                renderOverlay(moment.overlay);
                var upcoming = test.moments[state.momentIndex + 1];
                if (upcoming) {
                    new Image().src = upcoming.src;
                }
                var step = test.steps[stepAt(test, moment)];
                els.stepTitle.textContent = step.label;
                els.action.className = moment.outcome ? 'is-' + moment.outcome : (moment.verified ? 'is-verified' : '');
                els.action.innerHTML = (moment.verified ? '<span class="verified-badge">✓</span>' : '')
                    + (moment.waiting ? '<span class="wait-badge"></span>' : '') + escapeHtml(actionText(moment));
                var skipped = realGapMs(test, state.momentIndex) - holdMs(test, state.momentIndex) * playSpeed;
                els.stepTime.textContent = seconds(moment.atMs - step.startMs) + ' / ' + seconds(step.endMs - step.startMs);
                els.stepCount.textContent = skipped > 100 ? 'skipping ' + seconds(skipped)
                    : (moment.stepIndex ? 'step ' + moment.stepIndex + ' of ' + moment.totalSteps : '');
                renderProgress();

                els.prev.disabled = state.momentIndex === 0 && state.testIndex === 0;
                els.next.disabled = state.momentIndex === test.moments.length - 1 && state.testIndex === data.tests.length - 1;

                renderTrace(moment);
                renderDiagnostics(test);
            }

            function renderOverlay(o) {
                if (o && o.note) {
                    els.overlay.innerHTML = '<div class="proof-note">' + escapeHtml(o.note) + '</div>';
                    return;
                }
                if (!o || !o.vw || !o.vh || !o.w || !o.h) {
                    els.overlay.innerHTML = '';
                    return;
                }
                var pct = function (value, of) { return (value / of * 100) + '%'; };
                var html = '<div class="gesture-ring' + (o.proof ? ' is-proof' : '') + '" style="left:' + pct(o.x, o.vw) + ';top:' + pct(o.y, o.vh)
                    + ';width:' + pct(o.w, o.vw) + ';height:' + pct(o.h, o.vh) + '"></div>';
                if (o.options) {
                    html += '<ul class="gesture-options" style="left:' + pct(o.x, o.vw) + ';top:' + pct(o.y + o.h, o.vh)
                        + ';min-width:' + pct(o.w, o.vw) + '">'
                        + o.options.map(function (label) {
                            return '<li' + (label === o.selected ? ' class="is-selected"' : '') + '>' + escapeHtml(label) + '</li>';
                        }).join('') + '</ul>';
                }
                els.overlay.innerHTML = html;
            }

            function realGapMs(test, index) {
                var next = test.moments[index + 1];
                return next ? Math.max(0, (next.atMs || 0) - (test.moments[index].atMs || 0)) : 0;
            }

            function holdMs(test, index) {
                var moment = test.moments[index];
                var previous = test.moments[index - 1];
                var text = function (m) { return m.step + actionText(m); };
                var floor = MIN_FRAME_MS;
                if (!previous || text(previous) !== text(moment)) {
                    // A passing wait is a glimpse; everything else is there to be read.
                    floor = moment.waiting ? MIN_FRAME_MS
                        : Math.min(Math.max(MIN_CAPTION_MS, actionText(moment).length * READ_MS_PER_CHARACTER), MAX_CAPTION_MS);
                } else if (moment.overlay) {
                    floor = MIN_GESTURE_MS;
                }
                return Math.max(Math.min(realGapMs(test, index), MAX_HOLD_MS), floor) / playSpeed;
            }

            function renderTrace(moment) {
                if (!moment.selectorTrace) {
                    els.trace.hidden = true;
                    return;
                }
                els.trace.hidden = false;
                var rows = moment.selectorTrace.attempts.map(function (a) {
                    return '<tr><td>' + escapeHtml(a.description) + '</td><td>'
                        + (a.matchCount === 0 ? 'no matches' : a.matchCount + ' match' + (a.matchCount === 1 ? '' : 'es')) + '</td></tr>';
                }).join('');
                els.trace.innerHTML = '<h2>Selector attempts for "' + escapeHtml(moment.selectorTrace.target) + '"</h2><table>' + rows + '</table>';
            }

            function renderDiagnostics(test) {
                if (!test.diagnosticsDir) {
                    els.diagnostics.hidden = true;
                    return;
                }
                els.diagnostics.hidden = false;
                var dir = test.diagnosticsDir;
                var links = ['page.html', 'console.log', 'network.log', 'trace.log', 'browser-stderr.log'].map(function (file) {
                    return '<li><a href="' + dir + '/' + file + '" target="_blank" rel="noopener">' + file + '</a></li>';
                }).join('');
                els.diagnostics.innerHTML = '<h2>Diagnostics</h2><ul>' + links + '</ul>'
                    + '<pre>' + escapeHtml(test.diagnosticsReport || '') + '</pre>';
            }

            // The nearest moment from `from` in `step` direction, skipping
            // in-between frames when keyOnly; -1 when there is none.
            function nearestMoment(moments, from, step, keyOnly) {
                for (var i = from; i >= 0 && i < moments.length; i += step) {
                    if (!keyOnly || moments[i].key !== false) {
                        return i;
                    }
                }
                return -1;
            }

            function advanceMoment(keyOnly) {
                var next = nearestMoment(currentTest().moments, state.momentIndex + 1, 1, keyOnly);
                if (next !== -1) {
                    state.momentIndex = next;
                    renderMoment();
                    followOutline();
                    return true;
                }
                if (state.testIndex < data.tests.length - 1) {
                    selectTest(state.testIndex + 1, true);
                    return true;
                }
                return false;
            }

            function retreatMoment(keyOnly) {
                var previous = nearestMoment(currentTest().moments, state.momentIndex - 1, -1, keyOnly);
                if (previous !== -1) {
                    state.momentIndex = previous;
                    renderMoment();
                    followOutline();
                    return true;
                }
                if (state.testIndex > 0) {
                    var targetIndex = state.testIndex - 1;
                    var moments = data.tests[targetIndex].moments;
                    selectTest(targetIndex, true);
                    state.momentIndex = Math.max(0, nearestMoment(moments, moments.length - 1, -1, keyOnly));
                    renderMoment();
                    return true;
                }
                return false;
            }

            function stopPlaying() {
                if (playTimer) {
                    clearTimeout(playTimer);
                    playTimer = null;
                }
                if (playing) {
                    playing = false;
                    renderProgress();
                }
                els.play.setAttribute('aria-pressed', 'false');
            }

            function playTick() {
                if (!advanceMoment(false)) {
                    stopPlaying();
                    return;
                }
                playTimer = setTimeout(playTick, holdMs(currentTest(), state.momentIndex));
            }

            function startPlaying() {
                // At the very end there is nothing left to play, so start the test again.
                if (state.testIndex === data.tests.length - 1 && state.momentIndex === currentTest().moments.length - 1) {
                    state.momentIndex = 0;
                    renderMoment();
                    followOutline();
                }
                els.play.setAttribute('aria-pressed', 'true');
                playing = true;
                renderProgress();
                playTimer = setTimeout(playTick, holdMs(currentTest(), state.momentIndex));
            }

            els.sidebarList.addEventListener('click', function (event) {
                var button = event.target.closest('[data-test-index]');
                if (button) {
                    selectTest(Number(button.dataset.testIndex));
                }
            });

            // toggle doesn't bubble. A filter opens every group without
            // that becoming the remembered state.
            els.sidebarList.addEventListener('toggle', function (event) {
                if (event.target.dataset.group && !els.filter.value.trim()) {
                    openGroups[event.target.dataset.group] = event.target.open;
                }
            }, true);

            els.filter.addEventListener('input', renderSidebar);

            function selectMoment(event) {
                var target = event.target.closest('[data-moment-index]');
                if (target) {
                    stopPlaying();
                    state.momentIndex = Number(target.dataset.momentIndex);
                    renderMoment();
                }
            }

            els.steps.addEventListener('click', selectMoment);

            els.steps.addEventListener('click', selectStep);
            els.timeline.addEventListener('click', selectStep);

            els.prev.addEventListener('click', function () {
                stopPlaying();
                retreatMoment(true);
            });

            els.next.addEventListener('click', function () {
                stopPlaying();
                advanceMoment(true);
            });

            els.play.addEventListener('click', function () {
                if (playTimer) {
                    stopPlaying();
                } else {
                    startPlaying();
                }
            });

            els.speed.addEventListener('change', function () {
                playSpeed = Number(els.speed.value);
                renderProgress();
            });

            document.addEventListener('keydown', function (event) {
                if (event.target === els.filter) {
                    return;
                }
                if (event.key === 'ArrowLeft') {
                    els.prev.click();
                } else if (event.key === 'ArrowRight') {
                    els.next.click();
                } else if (event.key === ' ' || event.code === 'Space') {
                    event.preventDefault();
                    els.play.click();
                }
            });

            els.generator.textContent = 'Generated by Tetryon ' + data.generator.build + ' · ' + new Date(data.generator.at).toLocaleString();

            renderSummary();
            state.testIndex = initialTestIndex();
            data.tests.forEach(function (t) {
                if (!t.passed) {
                    revealTest(t);
                }
            });
            revealTest(currentTest());
            renderSidebar();
            renderTest();
        })();
        </script>
        </body>
        </html>
        HTML_WRAP;
    }
}
