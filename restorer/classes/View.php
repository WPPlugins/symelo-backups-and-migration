<?php
/**
 * The restorer page: HTML, CSS and JavaScript in one response.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

/**
 * A static page shell; the script fills it from the JSON state with
 * textContent only (no HTML from the server is ever inserted). Nothing
 * secret is in the page: restore and recovery pages read the token or key
 * from the address.
 *
 * No external resources: system fonts, inline CSS and JS allowed by the
 * Content-Security-Policy nonce.
 */
final class View {

	const TITLES = array(
		'restore'  => 'Restore',
		'recovery' => 'Site recovery',
	);

	/**
	 * The page.
	 *
	 * Restore and recovery pages show where the restore stands right away,
	 * from the server ($initial, see App::initial()), so the page says
	 * something useful even when its script can't run. A card that only CSS
	 * reveals after 15 seconds explains what to do when the script never
	 * starts; the script removes it as its first step.
	 *
	 * @param string               $mode    restore or recovery.
	 * @param string               $variant '' or "finished" (recovery file that has already run).
	 * @param string               $nonce   CSP nonce.
	 * @param string               $version Restorer version.
	 * @param array<string, mixed> $initial  Where the restore stands.
	 * @param string               $endpoint Address the page sends its requests to ('' = its own path).
	 */
	public static function page( string $mode, string $variant, string $nonce, string $version, array $initial = array(), string $endpoint = '' ): string {
		if ( 'finished' === $variant ) {
			return self::shell( $mode, self::finished( $mode ), false, $nonce, $version );
		}
		$body = self::loading( $mode, $initial ) . self::stalled( $mode ) . self::body() . self::help( $mode ) . self::log();
		return self::shell( $mode, $body, true, $nonce, $version, $endpoint );
	}

	/**
	 * A static page with one message and no script, for requests the
	 * restorer refuses (a wrong or expired link, a lockout, a server that
	 * lacks something).
	 *
	 * @param string   $mode       restore or recovery.
	 * @param string   $heading    Heading.
	 * @param string[] $paragraphs Paragraphs (plain text).
	 * @param string   $nonce      CSP nonce.
	 * @param string   $version    Restorer version.
	 */
	public static function notice( string $mode, string $heading, array $paragraphs, string $nonce, string $version ): string {
		$body = '
		<section class="sr-card sr-card--error">
			<h2>' . htmlspecialchars( $heading, ENT_QUOTES, 'UTF-8' ) . '</h2>';
		foreach ( $paragraphs as $paragraph ) {
			$body .= '
			<p>' . htmlspecialchars( (string) $paragraph, ENT_QUOTES, 'UTF-8' ) . '</p>';
		}
		$body .= '
		</section>';
		return self::shell( $mode, $body, false, $nonce, $version );
	}

	/**
	 * The page around a body.
	 *
	 * @param string $mode    restore or recovery.
	 * @param string $body    Body HTML (trusted).
	 * @param bool   $script  Whether to add the app's script.
	 * @param string $nonce    CSP nonce.
	 * @param string $version  Restorer version.
	 * @param string $endpoint Address the page sends its requests to ('' = its own path).
	 */
	private static function shell( string $mode, string $body, bool $script, string $nonce, string $version, string $endpoint = '' ): string {
		$title = self::TITLES[ $mode ] ?? 'Restore';
		$html  = '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>%TITLE% · Symelo Backups and Migration</title>
<style nonce="%NONCE%">' . self::css() . '</style>
</head>
<body>
<div class="sr-wrap" id="sr-app" data-mode="%MODE%" data-endpoint="%ENDPOINT%">
	<header class="sr-header">
		<span class="sr-logo" aria-hidden="true">S</span>
		<div>
			<h1>%TITLE%</h1>
			<p class="sr-sub">Symelo Backups and Migration</p>
		</div>
	</header>
	<main id="sr-main">%BODY%</main>
	<footer class="sr-footer">Symelo Backups and Migration %VERSION%</footer>
</div>
' . ( $script ? '<script nonce="%NONCE%" data-cfasync="false">' . self::script() . '</script>' : '' ) . '
</body>
</html>
';

		$html = strtr(
			$html,
			array(
				'%TITLE%'    => htmlspecialchars( $title, ENT_QUOTES, 'UTF-8' ),
				'%NONCE%'    => htmlspecialchars( $nonce, ENT_QUOTES, 'UTF-8' ),
				'%MODE%'     => htmlspecialchars( $mode, ENT_QUOTES, 'UTF-8' ),
				'%ENDPOINT%' => htmlspecialchars( $endpoint, ENT_QUOTES, 'UTF-8' ),
				'%VERSION%'  => htmlspecialchars( $version, ENT_QUOTES, 'UTF-8' ),
			)
		);
		// The body last: texts from the state must not be read as placeholders.
		$at = strpos( $html, '%BODY%' );
		return substr( $html, 0, (int) $at ) . $body . substr( $html, (int) $at + 6 );
	}

	/**
	 * Page body for a recovery file that has already run.
	 *
	 * @param string $mode recovery.
	 */
	private static function finished( string $mode ): string {
		unset( $mode );
		return '
		<section class="sr-card">
			<h2>This recovery file has finished</h2>
			<p>It has restored the site\'s files. For your security it won\'t run again.</p>
			<p>Delete the recovery file and its working folder from your server now. When you need one again, download a new recovery file in the plugin.</p>
		</section>';
	}

	/**
	 * Page body (all sections; the script shows the ones that apply).
	 */
	private static function body(): string {
		return <<<'HTML'


		<section class="sr-card" id="sr-message" hidden>
			<h2 id="sr-message-title" tabindex="-1"></h2>
			<p id="sr-message-text"></p>
		</section>

		<section class="sr-card" id="sr-summary" hidden aria-labelledby="sr-summary-title">
			<h2 id="sr-summary-title">Backup</h2>
			<dl class="sr-dl" id="sr-summary-list"></dl>
		</section>

		<section class="sr-card" id="sr-choose" hidden aria-labelledby="sr-choose-title">
			<h2 id="sr-choose-title">Choose a backup to restore</h2>
			<p class="sr-muted">These backups are stored on this server. The recovery file restores their files (plugins, themes, uploads, WordPress itself and other files) without WordPress; the database stays as it is. Once the site loads again, you can restore the database too on the Backups screen.</p>
			<div id="sr-choose-list"></div>
		</section>

		<section class="sr-card" id="sr-select" hidden aria-labelledby="sr-select-title">
			<h2 id="sr-select-title" tabindex="-1"></h2>
			<form id="sr-select-form" novalidate>
				<fieldset class="sr-fieldset">
					<legend>What to restore</legend>
					<div id="sr-select-components"></div>
				</fieldset>
				<div class="sr-check" id="sr-select-extra-row">
					<input type="checkbox" id="sr-select-extra">
					<label for="sr-select-extra">Also remove plugins and themes installed after the backup was made</label>
				</div>
				<div class="sr-field" id="sr-select-password-row" hidden>
					<label for="sr-select-password">Encryption password</label>
					<input type="password" id="sr-select-password" autocomplete="off">
					<p class="sr-help">This backup is encrypted. Enter the password from the backup settings (for a migration package: its package key).</p>
				</div>
				<p class="sr-field-error" id="sr-select-error" role="alert" hidden></p>
				<div class="sr-actions">
					<button type="submit" class="sr-button sr-button--primary">Continue</button>
					<button type="button" class="sr-button" id="sr-select-back">Back to the list</button>
				</div>
			</form>
		</section>

		<section class="sr-card" id="sr-checks" hidden aria-labelledby="sr-checks-title">
			<h2 id="sr-checks-title" tabindex="-1">Server check</h2>
			<p class="sr-muted" id="sr-checks-intro"></p>
			<ul class="sr-checklist" id="sr-checks-list"></ul>
			<div id="sr-confirms"></div>
			<p class="sr-field-error" id="sr-checks-error" role="alert" hidden></p>
			<div class="sr-actions">
				<button type="button" class="sr-button sr-button--primary" id="sr-start">Start</button>
				<button type="button" class="sr-button" id="sr-recheck">Check again</button>
				<button type="button" class="sr-button" id="sr-back" hidden></button>
				<button type="button" class="sr-button sr-button--link" id="sr-cancel" hidden>Cancel and go back to WordPress</button>
			</div>
		</section>

		<section class="sr-card" id="sr-progress" hidden aria-labelledby="sr-progress-title">
			<h2 id="sr-progress-title">Working on it</h2>
			<p class="sr-stepline" id="sr-stepline"></p>
			<div class="sr-bar" id="sr-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-labelledby="sr-progress-title">
				<div class="sr-bar__fill" id="sr-bar-fill"></div>
			</div>
			<p class="sr-progress-label"><span id="sr-percent">0%</span> <span id="sr-progress-label" aria-live="polite"></span></p>
			<p class="sr-meta" id="sr-meta"></p>
			<p class="sr-wait" id="sr-wait" role="status" hidden></p>
			<p class="sr-note" id="sr-resumed" hidden></p>
			<ol class="sr-steps" id="sr-steps"></ol>
			<p class="sr-muted">Keep this page open until it has finished. If the connection drops or you close the page, open the same address again: the work continues where it stopped.</p>
		</section>

		<section class="sr-card sr-card--error" id="sr-error" hidden aria-labelledby="sr-error-title">
			<h2 id="sr-error-title" tabindex="-1">Something went wrong</h2>
			<p id="sr-error-message" class="sr-strong"></p>
			<p id="sr-error-hint"></p>
			<p class="sr-detail" id="sr-error-detail" hidden></p>
			<div class="sr-actions">
				<button type="button" class="sr-button sr-button--primary" id="sr-retry">Try again</button>
				<button type="button" class="sr-button" id="sr-restart">Start this step over</button>
				<button type="button" class="sr-button sr-button--primary" id="sr-again" hidden>Try again</button>
				<button type="button" class="sr-button" id="sr-reload" hidden>Reload the page</button>
			</div>
			<p class="sr-help-link"><a href="#sr-help">What to do if it can't continue</a></p>
		</section>

		<section class="sr-card sr-card--done" id="sr-done" hidden aria-labelledby="sr-done-title">
			<h2 id="sr-done-title" tabindex="-1"></h2>
			<p id="sr-done-text"></p>
			<ul class="sr-notes" id="sr-done-notes"></ul>
			<div class="sr-actions">
				<a class="sr-button sr-button--primary" id="sr-done-link" href="#" hidden></a>
			</div>
		</section>

HTML;
	}

	/**
	 * The first card: where the restore stands, from the server, until the
	 * script has loaded the current state.
	 *
	 * @param string               $mode    restore or recovery.
	 * @param array<string, mixed> $initial phase, step, number, count, percent, started, error.
	 */
	private static function loading( string $mode, array $initial ): string {
		unset( $mode );
		$what  = 'restore';
		$phase = (string) ( $initial['phase'] ?? '' );
		$step  = (string) ( $initial['step'] ?? '' );
		$where = '';
		if ( '' !== $step && (int) ( $initial['count'] ?? 0 ) > 0 ) {
			$where = sprintf( 'step %1$d of %2$d (%3$s)', (int) $initial['number'], (int) $initial['count'], $step );
		}

		switch ( $phase ) {
			case 'running':
				$title = 'A restore is in progress';
				$text  = sprintf( 'It is at %1$s, about %2$d%% done.', '' !== $where ? $where : 'its first step', (int) ( $initial['percent'] ?? 0 ) );
				if ( ! empty( $initial['started'] ) ) {
					$text .= ' Started ' . gmdate( 'Y-m-d H:i', (int) $initial['started'] ) . ' UTC.';
				}
				break;
			case 'failed':
				$title = 'The ' . $what . ' has stopped';
				$text  = 'It stopped at ' . ( '' !== $where ? $where : 'a step' ) . ': ' . (string) ( $initial['error'] ?? '' );
				break;
			case 'blocked':
				$title = 'The ' . $what . ' can\'t start';
				$text  = (string) ( $initial['error'] ?? '' );
				break;
			case '':
				$title = 'Loading';
				$text  = '';
				break;
			default:
				$title = 'Getting the ' . $what . ' ready';
				$text  = 'Nothing has been changed yet.';
		}

		$html = '
		<noscript><section class="sr-card sr-card--error"><p>This page needs JavaScript. Turn it on in your browser and reload the page.</p></section></noscript>
		<div class="sr-notice" id="sr-notice" role="alert" hidden></div>

		<section class="sr-card" id="sr-loading" aria-labelledby="sr-loading-title">
			<h2 id="sr-loading-title">' . htmlspecialchars( $title, ENT_QUOTES, 'UTF-8' ) . '</h2>';
		if ( '' !== $text ) {
			$html .= '
			<p id="sr-loading-text">' . htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ) . '</p>';
		}
		return $html . '
			<p class="sr-muted" id="sr-loading-wait" role="status">Loading the current status…</p>
		</section>
';
	}

	/**
	 * Shown by CSS alone after 15 seconds; the script removes it when it starts.
	 *
	 * @param string $mode restore or recovery.
	 */
	private static function stalled( string $mode ): string {
		unset( $mode );
		$what = 'restore';
		return '
		<section class="sr-card sr-card--warn sr-stalled" id="sr-stalled" aria-labelledby="sr-stalled-title">
			<h2 id="sr-stalled-title">This page hasn\'t started</h2>
			<p>Its script should have taken over by now. A browser extension, or a service that optimizes your site\'s pages (for example Cloudflare\'s Rocket Loader or PageSpeed), has probably blocked it.</p>
			<ul class="sr-notes">
				<li>Reload the page. Nothing is lost: the ' . $what . ' keeps its progress on the server.</li>
				<li>Open this address in a private window or another browser, with extensions turned off.</li>
				<li>If your site uses Cloudflare, turn off Rocket Loader (Speed, Optimization) while you work here, then reload.</li>
			</ul>
			<p><a href="#sr-help">What to do if the ' . $what . ' can\'t continue</a></p>
		</section>
';
	}

	/**
	 * What to do when something goes wrong, per mode. Always on the page,
	 * so it helps even when the script doesn't run.
	 *
	 * @param string $mode restore or recovery.
	 */
	private static function help( string $mode ): string {
		$title = 'If the restore can\'t continue';
		if ( 'recovery' === $mode ) {
			$items = array(
				'Your progress is saved on the server after every step. Reload this page, or open the recovery file again later with its key: the restore continues where it stopped.',
				'A restore that stopped halfway can leave some files restored and others not, so finish it here: Try again continues the step that stopped, Start this step over repeats it.',
				'The recovery file restores files only. When WordPress loads again, restore the database of the backup on the Backups screen if the site needs it too.',
				'If WordPress doesn\'t load and this file can\'t continue, ask your hosting provider for help. The backups are in the folder whose name starts with symelo-backups-: in wp-content/uploads, or in the folder above the site\'s web root when the plugin moved them there.',
				'If this page stays on "Loading", a browser extension or an optimization service such as Cloudflare Rocket Loader may block its script: open the address in a private window, or turn the service off for this address, and reload.',
			);
		} else {
			$items = array(
				'Your progress is saved on the server after every step. Reload this page, or open this address again later: the restore continues where it stopped. This address works for two days, so keep this tab open or bookmark it.',
				'While the restore runs, visitors see a short maintenance message. A restore that stopped halfway can leave the site partly restored (for example new files with the old database), so finish it here: Try again continues the step that stopped, Start this step over repeats it.',
				'If this page doesn\'t open any more: when WordPress still loads, start the restore again under Backups in your dashboard. When it doesn\'t, upload the recovery file you downloaded under Backups, Recovery to the site\'s main folder and open it: it restores the files of a backup from this server without WordPress.',
				'Maintenance mode ends by itself 15 minutes after the restore\'s last step, and only this restore runs on the site until then. The backups are in the folder whose name starts with symelo-backups-: in wp-content/uploads, or in the folder above the site\'s web root when the plugin moved them there.',
				'If this page stays on "Loading", a browser extension or an optimization service such as Cloudflare Rocket Loader may block its script: open the address in a private window, or turn the service off for this address, and reload.',
			);
		}
		$html = '
		<section class="sr-card sr-rescue" id="sr-help" aria-labelledby="sr-help-title" tabindex="-1">
			<h2 id="sr-help-title">' . htmlspecialchars( $title, ENT_QUOTES, 'UTF-8' ) . '</h2>
			<ul class="sr-notes">';
		foreach ( $items as $item ) {
			$html .= '
				<li>' . htmlspecialchars( $item, ENT_QUOTES, 'UTF-8' ) . '</li>';
		}
		return $html . '
			</ul>
		</section>
';
	}

	/**
	 * The log: the restorer's own entries and every request of the page.
	 */
	private static function log(): string {
		return '
		<details class="sr-card sr-log" id="sr-log">
			<summary>Log <span class="sr-count" id="sr-log-count"></span></summary>
			<pre id="sr-log-text" tabindex="0" aria-label="Log"></pre>
			<div class="sr-actions">
				<button type="button" class="sr-button" id="sr-log-copy">Copy the log</button>
			</div>
		</details>
';
	}

	/**
	 * Styles (the visual language of the Symelo plugins).
	 */
	private static function css(): string {
		return <<<'CSS'
:root {
	--sr-accent: #6d28d9;
	--sr-accent-hover: #5b21b6;
	--sr-accent-soft: #f4f0ff;
	--sr-text: #1e1e1e;
	--sr-muted: #646970;
	--sr-border: #e2e4e7;
	--sr-bg: #f6f7f9;
	--sr-radius: 10px;
	--sr-shadow: 0 1px 2px rgba(16, 24, 40, 0.05);
	--sr-ok: #15803d;
	--sr-ok-soft: #e8f6ed;
	--sr-bad: #b42318;
	--sr-bad-soft: #fdecea;
	--sr-warn: #8a5300;
	--sr-warn-soft: #fcf3e6;
}
* { box-sizing: border-box; }
[hidden] { display: none !important; }
html { -webkit-text-size-adjust: 100%; }
body {
	background: var(--sr-bg);
	color: var(--sr-text);
	font: 14px/1.55 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
	margin: 0;
}
a { color: var(--sr-accent); }
a:hover { color: var(--sr-accent-hover); }
:focus-visible { outline: 2px solid var(--sr-accent); outline-offset: 2px; }
.sr-wrap { margin: 0 auto; max-width: 760px; padding: 32px 16px 48px; }
.sr-header { align-items: center; display: flex; gap: 12px; margin: 0 0 20px; }
.sr-header h1 { font-size: 20px; font-weight: 600; line-height: 1.3; margin: 0; }
.sr-sub { color: var(--sr-muted); font-size: 13px; margin: 0; }
.sr-logo {
	align-items: center;
	background: linear-gradient(135deg, #7c3aed, #4f46e5);
	border-radius: 8px;
	box-shadow: 0 1px 2px rgba(79, 70, 229, 0.35);
	color: #fff;
	display: inline-flex;
	flex: none;
	font-size: 17px;
	font-weight: 700;
	height: 34px;
	justify-content: center;
	width: 34px;
}
.sr-card {
	background: #fff;
	border: 1px solid var(--sr-border);
	border-radius: var(--sr-radius);
	box-shadow: var(--sr-shadow);
	margin: 0 0 16px;
	padding: 20px 24px;
}
.sr-card h2 { font-size: 16px; font-weight: 600; margin: 0 0 8px; }
.sr-card h2:focus { outline: none; }
.sr-card p { margin: 0 0 10px; }
.sr-card--error { border-left: 4px solid var(--sr-bad); }
.sr-card--done { border-left: 4px solid var(--sr-ok); }
.sr-muted { color: var(--sr-muted); }
.sr-strong { font-weight: 600; }
.sr-notice {
	background: var(--sr-bad-soft);
	border: 1px solid #f3c6c2;
	border-radius: var(--sr-radius);
	color: var(--sr-bad);
	margin: 0 0 16px;
	padding: 12px 16px;
}
.sr-button {
	align-items: center;
	appearance: none;
	background: #fff;
	border: 1px solid #c3c4c7;
	border-radius: 6px;
	color: var(--sr-text);
	cursor: pointer;
	display: inline-flex;
	font: inherit;
	font-weight: 500;
	gap: 6px;
	justify-content: center;
	min-height: 36px;
	padding: 0 16px;
	text-decoration: none;
}
.sr-button:hover { border-color: #8c8f94; color: var(--sr-text); }
.sr-button--primary { background: var(--sr-accent); border-color: var(--sr-accent); color: #fff; }
.sr-button--primary:hover { background: var(--sr-accent-hover); border-color: var(--sr-accent-hover); color: #fff; }
.sr-button--link { background: none; border-color: transparent; color: var(--sr-muted); }
.sr-button--link:hover { border-color: transparent; color: var(--sr-bad); text-decoration: underline; }
.sr-button:disabled { cursor: not-allowed; opacity: 0.55; }
.sr-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; }
.sr-field { margin: 0 0 14px; }
.sr-field label, .sr-fieldset legend { display: block; font-weight: 500; margin: 0 0 4px; }
.sr-fieldset { border: 0; margin: 0 0 12px; padding: 0; }
.sr-inline { display: flex; gap: 8px; }
input[type="text"], input[type="password"], input[type="url"] {
	background: #fff;
	border: 1px solid #8c8f94;
	border-radius: 6px;
	color: var(--sr-text);
	font: inherit;
	min-height: 36px;
	padding: 6px 10px;
	width: 100%;
}
input[type="text"]:focus, input[type="password"]:focus, input[type="url"]:focus {
	border-color: var(--sr-accent);
	box-shadow: 0 0 0 1px var(--sr-accent);
	outline: none;
}
input[type="checkbox"] { accent-color: var(--sr-accent); height: 16px; margin: 3px 0 0; width: 16px; }
.sr-help { color: var(--sr-muted); font-size: 13px; margin: 4px 0 0; }
.sr-field-error { color: var(--sr-bad); font-weight: 500; }
.sr-grid { display: grid; gap: 0 16px; grid-template-columns: 1fr 1fr; }
.sr-check { align-items: flex-start; display: flex; gap: 8px; margin: 0 0 10px; }
.sr-check label { font-weight: 400; margin: 0; }
.sr-dl { display: grid; gap: 6px 16px; grid-template-columns: max-content 1fr; margin: 0; }
.sr-dl dt { color: var(--sr-muted); }
.sr-dl dd { margin: 0; overflow-wrap: anywhere; }
.sr-checklist, .sr-steps, .sr-notes { list-style: none; margin: 0; padding: 0; }
.sr-checklist li { border-top: 1px solid var(--sr-border); display: flex; gap: 10px; padding: 10px 0; }
.sr-checklist li:first-child { border-top: 0; }
.sr-icon {
	align-items: center;
	border-radius: 50%;
	display: inline-flex;
	flex: none;
	font-size: 12px;
	font-weight: 700;
	height: 22px;
	justify-content: center;
	margin-top: 1px;
	width: 22px;
}
.sr-icon--ok, .sr-icon--done { background: var(--sr-ok-soft); color: var(--sr-ok); }
.sr-icon--warn { background: var(--sr-warn-soft); color: var(--sr-warn); }
.sr-icon--fail, .sr-icon--failed { background: var(--sr-bad-soft); color: var(--sr-bad); }
.sr-icon--running { background: var(--sr-accent-soft); color: var(--sr-accent); }
.sr-icon--pending { background: #f0f0f1; color: var(--sr-muted); }
.sr-check-text strong { display: block; }
.sr-confirm { background: var(--sr-warn-soft); border-radius: 6px; margin: 12px 0 0; padding: 10px 12px; }
.sr-confirm .sr-check { margin: 0; }
.sr-bar { background: #eef0f3; border-radius: 999px; height: 10px; overflow: hidden; }
.sr-bar__fill { background: linear-gradient(90deg, #7c3aed, #6d28d9); height: 100%; transition: width 0.4s ease; width: 0; }
.sr-progress-label { margin: 10px 0 14px; }
#sr-percent { font-variant-numeric: tabular-nums; font-weight: 600; }
.sr-steps li { align-items: center; display: flex; gap: 10px; padding: 4px 0; }
.sr-steps li.is-pending { color: var(--sr-muted); }
.sr-steps li.is-running { font-weight: 600; }
.sr-notes li { margin: 0 0 6px; padding-left: 16px; position: relative; }
.sr-notes li::before { color: var(--sr-muted); content: "•"; left: 2px; position: absolute; }
.sr-table { border-collapse: collapse; width: 100%; }
.sr-table th, .sr-table td { border-top: 1px solid var(--sr-border); padding: 10px 8px; text-align: left; vertical-align: top; }
.sr-table th { border-top: 0; color: var(--sr-muted); font-size: 12px; font-weight: 500; }
.sr-table td:last-child { text-align: right; }
.sr-badge { border-radius: 999px; display: inline-block; font-size: 12px; font-weight: 500; margin: 2px 4px 0 0; padding: 1px 8px; }
.sr-badge--ok { background: var(--sr-ok-soft); color: var(--sr-ok); }
.sr-badge--warn { background: var(--sr-warn-soft); color: var(--sr-warn); }
.sr-badge--bad { background: var(--sr-bad-soft); color: var(--sr-bad); }
.sr-badge--info { background: var(--sr-accent-soft); color: var(--sr-accent); }
.sr-log summary { cursor: pointer; font-weight: 600; }
.sr-count { color: var(--sr-muted); font-weight: 400; }
.sr-log pre {
	background: #1e1e1e;
	border-radius: 6px;
	color: #e6e6e6;
	font: 12px/1.5 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
	margin: 12px 0 0;
	max-height: 320px;
	overflow: auto;
	padding: 12px;
	white-space: pre-wrap;
	word-break: break-word;
}
.sr-card--warn { border-left: 4px solid var(--sr-warn); }
.sr-stalled {
	animation: sr-reveal 0s linear 15s forwards;
	border-width: 0;
	height: 0;
	margin: 0;
	overflow: hidden;
	padding: 0;
	visibility: hidden;
}
@keyframes sr-reveal {
	to { border-width: 1px 1px 1px 4px; height: auto; margin: 0 0 16px; overflow: visible; padding: 20px 24px; visibility: visible; }
}
.sr-stepline { font-weight: 600; margin: 0 0 10px; }
.sr-meta { color: var(--sr-muted); font-size: 13px; font-variant-numeric: tabular-nums; margin: -6px 0 12px; }
.sr-wait, .sr-note { border-radius: 6px; margin: 0 0 12px; padding: 8px 12px; }
.sr-wait { background: var(--sr-accent-soft); color: var(--sr-text); font-variant-numeric: tabular-nums; }
.sr-note { background: var(--sr-ok-soft); color: var(--sr-text); }
.sr-detail {
	background: #f6f7f7;
	border-radius: 6px;
	color: var(--sr-muted);
	font: 12px/1.5 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
	overflow-wrap: anywhere;
	padding: 8px 12px;
}
.sr-card .sr-help-link { margin: 12px 0 0; }
.sr-rescue:focus { outline: none; }
.sr-rescue .sr-notes li { font-size: 13px; margin-bottom: 8px; }
.sr-footer { color: var(--sr-muted); font-size: 12px; margin-top: 24px; text-align: center; }
.sr-visually-hidden {
	clip: rect(0 0 0 0);
	clip-path: inset(50%);
	height: 1px;
	overflow: hidden;
	position: absolute;
	white-space: nowrap;
	width: 1px;
}
@media (max-width: 600px) {
	.sr-wrap { padding-top: 20px; }
	.sr-card { padding: 16px; }
	.sr-grid { grid-template-columns: 1fr; }
	.sr-dl { grid-template-columns: 1fr; }
	.sr-dl dd { margin-bottom: 6px; }
	.sr-table thead { display: none; }
	.sr-table tr { border-top: 1px solid var(--sr-border); display: block; padding: 8px 0; }
	.sr-table td { border: 0; display: block; padding: 2px 0; text-align: left; }
	.sr-table td:last-child { text-align: left; }
}
@media (prefers-reduced-motion: reduce) {
	.sr-bar__fill { transition: none; }
}
CSS;
	}

	/**
	 * The app script.
	 */
	private static function script(): string {
		return <<<'JS'
(function () {
	'use strict';

	// The script runs: the card that explains a blocked script isn't needed.
	var stalled = document.getElementById('sr-stalled');
	if (stalled && stalled.parentNode) {
		stalled.parentNode.removeChild(stalled);
	}
	var app = document.getElementById('sr-app');
	if (!app) {
		return;
	}
	if (!window.fetch || !window.Promise || !window.JSON || !window.URLSearchParams) {
		var waiting = document.getElementById('sr-loading-wait');
		if (waiting) {
			waiting.textContent = 'This browser is too old for this page. Open the same address in a current version of Chrome, Firefox, Safari or Edge.';
		}
		return;
	}

	var MODE = app.getAttribute('data-mode');
	// Inside WordPress the restorer answers at the site's address with ?symelo-restore=ID.
	var ENDPOINT = app.getAttribute('data-endpoint') || window.location.pathname;
	var STORE_KEY = 'symeloRestorerKey-' + MODE;
	var SECTIONS = ['sr-loading', 'sr-message', 'sr-summary', 'sr-choose', 'sr-select', 'sr-checks', 'sr-progress', 'sr-error', 'sr-done'];
	var PARTS = { database: 'Database', plugins: 'Plugins', themes: 'Themes', uploads: 'Media uploads', others: 'Other files in wp-content', core: 'WordPress core files' };
	var WORDS = {
		restore: { start: 'Start the restore', done: 'Your site has been restored', link: 'Go to your dashboard', intro: 'Nothing has been changed yet. The restore replaces the parts listed above with the backup.', what: 'restore', running: 'Restoring' },
		recovery: { start: 'Start the restore', done: 'The files have been restored', link: 'Go to your dashboard', intro: 'Nothing has been changed yet. The restore replaces the files you chose with the backup\'s; the database stays as it is.', what: 'restore', running: 'Restoring' }
	}[MODE] || { what: 'restore', running: 'Working' };
	// Seconds a request may take before the page stops waiting for it. A work
	// step ends after about 15 seconds; the server may let one run for up to 2 minutes.
	var TIMEOUTS = { run: 180, retry: 60, start: 120, check: 120, select: 120 };
	var DEFAULT_TIMEOUT = 45;
	var MAX_FAILURES = 6;

	var key = '';
	var logNext = 0;
	var logCount = 0;
	var looping = false;
	var autoChecked = false;
	var state = null;
	var chosen = null;
	var pending = null;
	var busySince = 0;
	var serverOffset = 0;
	var firstState = true;
	var againAction = null;
	var crashed = false;
	var revived = 0;
	var idleSince = 0;
	var busyBeat = 0;
	// The page's own log lines survive a reload of this tab, so a copied log
	// still shows what the page did before (sessionStorage, this tab only).
	var LOG_KEY = 'symeloRestorerLog:' + ENDPOINT;
	var pageLines = [];

	function el(id) { return document.getElementById(id); }
	function show(id, visible) { var n = el(id); if (n) { n.hidden = !visible; } }
	function only(ids) { SECTIONS.forEach(function (id) { show(id, ids.indexOf(id) !== -1); }); }
	function clear(node) { while (node.firstChild) { node.removeChild(node.firstChild); } }
	function make(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined && text !== null) { n.textContent = String(text); }
		return n;
	}
	function sleep(ms) { return new Promise(function (resolve) { window.setTimeout(resolve, ms); }); }
	function safeUrl(url) { return typeof url === 'string' && /^https?:\/\//i.test(url) ? url : ''; }
	function size(bytes) {
		var units = ['bytes', 'KB', 'MB', 'GB', 'TB'];
		var value = Number(bytes) || 0;
		var unit = 0;
		while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit++; }
		return (unit ? value.toFixed(1) : String(Math.round(value))) + ' ' + units[unit];
	}
	function when(seconds) { return seconds ? new Date(seconds * 1000).toLocaleString() : ''; }
	function parts(list) { return (Array.isArray(list) ? list : []).map(function (part) { return PARTS[part] || part; }).join(', '); }
	function focus(id) { var n = el(id); if (n) { n.focus(); } }
	function seconds(ms) { return (Math.max(0, ms) / 1000).toFixed(1) + ' s'; }
	function duration(total) {
		total = Math.max(0, Math.round(total));
		var h = Math.floor(total / 3600);
		var m = Math.floor((total % 3600) / 60);
		var s = total % 60;
		if (h) { return h + ' h ' + m + ' min'; }
		return m ? m + ' min ' + s + ' s' : s + ' s';
	}
	function serverNow() { return (Date.now() + serverOffset) / 1000; }
	// Plain text of an answer that isn't JSON (an error page), shortened.
	function excerpt(text) {
		return String(text || '').replace(/<(script|style)[\s\S]*?<\/\1>/gi, ' ').replace(/<[^>]*>/g, ' ').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240);
	}

	// The key of a link is in its fragment (#token= or #key=), which the
	// browser never sends; older links have it in the query. It is kept for
	// this tab (a reload still works) and taken out of the address bar.
	function readKey() {
		var hash = new URLSearchParams(window.location.hash.replace(/^#/, ''));
		var params = new URLSearchParams(window.location.search);
		var found = hash.get('token') || hash.get('key') || params.get('token') || params.get('key') || '';
		if (found) {
			rememberKey(found);
			try { window.history.replaceState(null, '', ENDPOINT); } catch (e) { /* The address keeps it. */ }
		} else {
			try { found = window.sessionStorage.getItem(STORE_KEY) || ''; } catch (e) { found = ''; }
		}
		return found;
	}
	function rememberKey(value) {
		try {
			if (value) { window.sessionStorage.setItem(STORE_KEY, value); } else { window.sessionStorage.removeItem(STORE_KEY); }
		} catch (e) { /* Private mode: the key is asked again after a reload. */ }
	}

	/*
	 * One request to the restorer. Never rejects and never waits forever:
	 * the answer is {status, json, text, own, timeout, network, ms, action}.
	 * Every request is written to the log.
	 */
	function api(action, data) {
		var body = { action: action, log_from: logNext };
		Object.keys(data || {}).forEach(function (name) { body[name] = data[name]; });
		var limit = (TIMEOUTS[action] || DEFAULT_TIMEOUT) * 1000;
		var started = Date.now();
		var controller = typeof window.AbortController === 'function' ? new window.AbortController() : null;
		var timer = 0;
		var options = {
			method: 'POST',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { 'Content-Type': 'application/json', 'X-Symelo-Key': key },
			body: JSON.stringify(body)
		};
		if (controller) { options.signal = controller.signal; }
		var expire = null;
		pending = { action: action, since: started, limit: limit / 1000, beats: 0, expire: function () { if (expire) { expire(); } } };

		var request = fetch(ENDPOINT, options).then(function (response) {
			return response.text().then(function (text) {
				var json = null;
				try { json = text ? JSON.parse(text) : null; } catch (e) { json = null; }
				if (!json || typeof json !== 'object' || Array.isArray(json)) { json = null; }
				return { status: response.status, json: json, text: text, own: response.headers.get('X-Symelo-Restorer') === '1' };
			}, function () {
				return { status: response.status, json: null, text: '', own: false, network: response.status === 0 };
			});
		}, function () {
			return { status: 0, json: null, text: '', own: false, network: true };
		});
		var timeout = new Promise(function (resolve) {
			expire = function () {
				if (controller) {
					try { controller.abort(); } catch (e) { /* Already finished. */ }
				}
				resolve({ status: 0, json: null, text: '', own: false, timeout: true });
			};
			timer = window.setTimeout(expire, limit);
		});

		return Promise.race([request, timeout]).then(function (result) {
			window.clearTimeout(timer);
			if (pending && pending.since === started) { pending = null; }
			result.action = action;
			result.ms = Date.now() - started;
			result.limit = limit / 1000;
			// Our answers carry this header; without it (a proxy dropped it), our JSON shape.
			result.ours = result.own || !!(result.json && typeof result.json.ok === 'boolean' && ('state' in result.json || 'code' in result.json || 'message' in result.json || 'busy' in result.json));
			if (result.json && result.json.state && typeof result.json.state.now === 'number') {
				serverOffset = result.json.state.now * 1000 - Date.now();
			}
			logRequest(result);
			return result;
		});
	}

	function logRequest(result) {
		var name = 'Request "' + result.action + '"';
		if (result.timeout) {
			localLog(name + ': no answer within ' + result.limit + ' s.', 'error');
			return;
		}
		if (result.network) {
			localLog(name + ': the server could not be reached (connection failed after ' + seconds(result.ms) + ').', 'error');
			return;
		}
		var line = name + ': HTTP ' + result.status + ' in ' + seconds(result.ms);
		var json = result.json || {};
		if (result.status === 200 && result.json) {
			var now = json.state && json.state.phase === 'running' && json.state.label ? json.state.label : '';
			localLog(line + (result.action === 'run' && now ? ': ' + now + '.' : '.'));
			return;
		}
		if (result.status === 409 && json.busy) {
			localLog(line + ': the server is still working on the previous step.');
			return;
		}
		var detail = json.message || (json.code ? 'code ' + json.code : '') || excerpt(result.text);
		localLog(line + (result.json ? '' : ' (not data for this page)') + (detail ? ': ' + detail : '.'), 'error');
	}

	function technical(result) {
		var what = result.timeout ? 'got no answer within ' + result.limit + ' s'
			: (result.network ? 'could not reach the server (after ' + seconds(result.ms) + ')' : 'got HTTP ' + result.status + ' after ' + seconds(result.ms));
		return 'Technical details: request "' + result.action + '" ' + what + '.' + (!result.json && result.text ? ' Answer: ' + excerpt(result.text) : '');
	}

	// What a failed request means for the person, and what to do.
	function explain(result) {
		var json = result.json || {};
		var detail = excerpt(result.text);
		var info;
		if (result.timeout) {
			info = { title: 'The server didn\'t answer', message: 'The page waited ' + result.limit + ' seconds for the server without an answer.', hint: 'The server may still be working: click Try again, and the ' + WORDS.what + ' continues from its last saved point. If it keeps happening, the host may stop or block long requests; copy the log and send it to your hosting provider.' };
		} else if (result.network) {
			info = { title: 'The server couldn\'t be reached', message: 'The connection to the server failed or was interrupted.', hint: 'Check your internet connection, then click Try again. Your progress is saved on the server.' };
		} else if (result.status === 200 && !result.json) {
			info = { title: 'The server\'s answer couldn\'t be read', message: detail ? 'Instead of data for this page, the server sent: "' + detail + '"' : 'The server sent an empty answer.', hint: 'Something on the server changed the answer, such as PHP warnings, a security service or a cache. Click Try again. If it keeps happening, copy the log and send it to your hosting provider.' };
		} else if (result.status === 403 && !result.ours) {
			info = { title: 'A firewall blocked the request', message: 'The server, or a security service in front of it, refused the request (HTTP 403).' + (detail ? ' It said: "' + detail + '"' : ''), hint: 'Security plugins, ModSecurity or services like Cloudflare can block this page. Ask your hosting provider to allow requests to this address, or pause the firewall while you work here, then click Try again.' };
		} else if (result.status === 404) {
			info = { title: 'This page is gone from the server', message: 'The server says this address no longer exists (HTTP 404).', hint: MODE === 'recovery' ? 'Check that the recovery file is still on the server, then reload the page.' : 'If the restore had finished, it removed itself and your site is ready: open it in a new tab to check. Otherwise start the restore again from the Backups screen, or use your recovery file.' };
		} else if (result.status === 429 && !result.ours) {
			info = { title: 'The server is limiting requests', message: 'The server refused the request because of too many requests (HTTP 429).', hint: 'Wait a minute, then click Try again.' };
		} else if (result.status >= 500) {
			info = { title: 'The server stopped the request', message: result.ours && json.message ? json.message : 'The server answered with an error (HTTP ' + result.status + ')' + (detail ? ': "' + detail + '"' : '.'), hint: 'This is usually a time or memory limit of the host. Click Try again: the ' + WORDS.what + ' continues from its last saved point. The PHP error log in your hosting account shows more.' };
		} else {
			info = { title: 'Something went wrong', message: json.message || ('The server answered with HTTP ' + result.status + (detail ? ': "' + detail + '"' : '.')), hint: json.hint || 'Click Try again. If it keeps happening, copy the log and contact support.' };
		}
		info.detail = technical(result);
		return info;
	}

	function notice(text) {
		var n = el('sr-notice');
		n.textContent = text || '';
		n.hidden = !text;
	}
	function fieldError(id, text) {
		var n = id ? el(id) : null;
		if (!n) { notice(text); return; }
		n.textContent = text || '';
		n.hidden = !text;
	}
	function message(title, text) {
		only(['sr-message']);
		el('sr-message-title').textContent = title;
		el('sr-message-text').textContent = text;
		focus('sr-message-title');
	}

	// Our own answers that end the page: a used or wrong link, a lockout, a finished recovery file.
	function terminal(result) {
		var json = result.json || {};
		if (!result.ours) { return false; }
		if (result.status === 403) {
			rememberKey('');
			message('This link can\'t be used', MODE === 'recovery' ? 'The key isn\'t right for this recovery file. Use the key shown when the file was set up under Backups → Recovery.' : 'It has expired, was already used, or isn\'t complete. If a restore had finished, your site is ready: open it in a new tab. Otherwise go back to the Backups screen in WordPress and start again.');
			return true;
		}
		if (result.status === 429) {
			message('Too many attempts', json.message || 'Try again in 15 minutes.');
			return true;
		}
		if (result.status === 410) {
			rememberKey('');
			message('This recovery file has finished', json.message || 'Delete it from your server.');
			return true;
		}
		return false;
	}

	// Show an answer: the new state, or an error next to the form that sent the request.
	function handle(result, errorField, keepView) {
		var json = result.json || {};
		if (json.state) { addLog(json.state.log, json.state.log_next); }
		if (result.status === 200 && json.state) {
			notice('');
			render(json.state);
			return true;
		}
		if (terminal(result)) {
			return false;
		}
		if (json.state && !keepView) { render(json.state); }
		var info = explain(result);
		fieldError(errorField, info.message + ' ' + info.hint);
		return false;
	}

	function addLog(entries, next) {
		if (!entries || !entries.length) {
			if (typeof next === 'number') { logNext = Math.max(logNext, next); }
			return;
		}
		var pre = el('sr-log-text');
		var atEnd = pre.scrollTop + pre.clientHeight >= pre.scrollHeight - 8;
		entries.forEach(function (entry) {
			var time = new Date(entry.t * 1000).toLocaleTimeString();
			var level = entry.l === 'error' ? 'ERROR ' : (entry.l === 'warning' ? 'Warning: ' : '');
			pre.appendChild(document.createTextNode('[' + time + '] ' + level + entry.m + '\n'));
			logCount++;
		});
		el('sr-log-count').textContent = '(' + logCount + ')';
		if (typeof next === 'number') { logNext = next; }
		if (atEnd) { pre.scrollTop = pre.scrollHeight; }
	}
	// A line from the page itself (requests, waiting, errors).
	function localLog(text, level) {
		var pre = el('sr-log-text');
		if (!pre) { return; }
		var line = '[' + new Date().toLocaleTimeString() + '] ' + (level === 'error' ? 'ERROR ' : '') + 'Page: ' + text;
		pre.appendChild(document.createTextNode(line + '\n'));
		logCount++;
		el('sr-log-count').textContent = '(' + logCount + ')';
		pre.scrollTop = pre.scrollHeight;
		if (level === 'error') { el('sr-log').open = true; }
		pageLines.push(line);
		if (pageLines.length > 400) { pageLines = pageLines.slice(-300); }
		try { window.sessionStorage.setItem(LOG_KEY, JSON.stringify(pageLines)); } catch (e) { /* Private mode or full: the lines stay on the page only. */ }
	}
	// Lines this tab logged before it was reloaded.
	function earlierLines() {
		var lines = [];
		try { lines = JSON.parse(window.sessionStorage.getItem(LOG_KEY) || '[]'); } catch (e) { lines = []; }
		if (!Array.isArray(lines) || !lines.length) { return; }
		var pre = el('sr-log-text');
		pre.appendChild(document.createTextNode('--- Before this page was reloaded ---\n'));
		lines.slice(-300).forEach(function (line) { pre.appendChild(document.createTextNode(String(line) + '\n')); });
		pre.appendChild(document.createTextNode('--- After the reload ---\n'));
		pageLines = lines.slice(-300);
	}
	function forgetLines() {
		pageLines = [];
		try { window.sessionStorage.removeItem(LOG_KEY); } catch (e) { /* Nothing to forget. */ }
	}

	function render(next) {
		try {
			renderState(next);
		} catch (error) {
			pageError(error);
		}
	}

	function renderState(next) {
		state = next;
		if (firstState) {
			firstState = false;
			if ((next.phase === 'running' || next.phase === 'failed') && next.started) {
				var note = 'This ' + WORDS.what + ' was already started on ' + when(next.started) + '. ' + (next.phase === 'running' ? 'This page continues it from where it is.' : 'It is paused at the step shown below.');
				el('sr-resumed').textContent = note;
				show('sr-resumed', true);
				localLog(note);
			}
		}
		renderSummary(next.summary);
		switch (next.phase) {
			case 'choose':
				only(['sr-choose']);
				renderChoose(next.backups || []);
				break;
			case 'ready':
				only(['sr-summary', 'sr-checks']);
				renderChecks(next);
				break;
			case 'running':
				only(['sr-summary', 'sr-progress']);
				renderProgress(next);
				loop();
				break;
			case 'failed':
				only(['sr-summary', 'sr-progress', 'sr-error']);
				renderProgress(next);
				renderError(next.error || {}, true);
				break;
			case 'blocked':
				only(['sr-error']);
				renderError(next.error || {}, false);
				break;
			case 'done':
				only(['sr-done']);
				renderDone(next.done || {});
				break;
			default:
				message('Unexpected state', 'Reload the page.');
		}
	}

	function renderSummary(summary) {
		var list = el('sr-summary-list');
		clear(list);
		if (!summary) { return; }
		var rows = [
			['Backup from', when(summary.created)],
			['Site', summary.name ? summary.name + ' (' + summary.home + ')' : summary.home],
			['Contains', parts(summary.components)],
			['Size', size(summary.size)],
			['Type', String(summary.type || '') + (summary.chain > 1 ? ', ' + summary.chain + ' backups in a row' : '')],
			['Note', summary.note],
			['Encrypted', summary.encrypted ? 'Yes' : '']
		];
		rows.forEach(function (row) {
			if (!row[1]) { return; }
			list.appendChild(make('dt', '', row[0]));
			list.appendChild(make('dd', '', row[1]));
		});
		el('sr-summary-title').textContent = 'Backup';
	}

	function renderChoose(backups) {
		var holder = el('sr-choose-list');
		clear(holder);
		if (!backups.length) {
			holder.appendChild(make('p', 'sr-muted', 'No backups were found in this site\'s backup folder.'));
			return;
		}
		var table = make('table', 'sr-table');
		var head = make('thead');
		var headRow = make('tr');
		['Backup', 'Contains', 'Size', ''].forEach(function (title) { headRow.appendChild(make('th', '', title)); });
		head.appendChild(headRow);
		table.appendChild(head);
		var body = make('tbody');
		backups.forEach(function (backup) {
			var row = make('tr');
			var first = make('td');
			first.appendChild(make('strong', '', when(backup.created)));
			first.appendChild(make('div', 'sr-muted', backup.type + (backup.note ? ' · ' + backup.note : '')));
			if (backup.verified) { first.appendChild(make('span', 'sr-badge sr-badge--ok', 'Verified')); } else { first.appendChild(make('span', 'sr-badge sr-badge--warn', 'Not verified')); }
			if (backup.encrypted) { first.appendChild(make('span', 'sr-badge sr-badge--info', 'Encrypted')); }
			if (backup.foreign) { first.appendChild(make('span', 'sr-badge sr-badge--warn', 'From ' + backup.home)); }
			if (!backup.complete) { first.appendChild(make('span', 'sr-badge sr-badge--bad', 'Files missing')); }
			row.appendChild(first);
			row.appendChild(make('td', '', parts(backup.components)));
			row.appendChild(make('td', '', size(backup.size)));
			var cell = make('td');
			var button = make('button', 'sr-button', 'Restore…');
			button.type = 'button';
			button.disabled = !backup.complete;
			button.setAttribute('aria-label', 'Restore the backup from ' + when(backup.created));
			button.addEventListener('click', function () { openSelect(backup); });
			cell.appendChild(button);
			row.appendChild(cell);
			body.appendChild(row);
		});
		table.appendChild(body);
		holder.appendChild(table);
	}

	function openSelect(backup) {
		chosen = backup;
		only(['sr-select']);
		fieldError('sr-select-error', '');
		el('sr-select-title').textContent = 'Restore the backup from ' + when(backup.created);
		var holder = el('sr-select-components');
		clear(holder);
		(backup.components || []).forEach(function (part) {
			var line = make('div', 'sr-check');
			var box = make('input');
			box.type = 'checkbox';
			box.id = 'sr-part-' + part;
			box.value = part;
			box.checked = part !== 'core';
			var label = make('label', '', PARTS[part] || part);
			label.htmlFor = box.id;
			line.appendChild(box);
			line.appendChild(label);
			holder.appendChild(line);
		});
		var components = backup.components || [];
		show('sr-select-extra-row', !!backup.can_clean && (components.indexOf('plugins') !== -1 || components.indexOf('themes') !== -1));
		el('sr-select-extra').checked = false;
		show('sr-select-password-row', !!backup.needs_password);
		el('sr-select-password').value = '';
		focus('sr-select-title');
	}

	function renderChecks(current) {
		var checks = current.checks || [];
		var list = el('sr-checks-list');
		var confirms = el('sr-confirms');
		clear(list);
		clear(confirms);
		fieldError('sr-checks-error', '');
		el('sr-checks-intro').textContent = WORDS.intro || '';
		el('sr-start').textContent = WORDS.start || 'Start';

		show('sr-cancel', MODE === 'restore');
		show('sr-back', MODE !== 'restore');
		el('sr-back').textContent = 'Choose another backup';

		if (!checks.length) {
			list.appendChild(make('li', 'sr-muted', 'Checking the server…'));
			el('sr-start').disabled = true;
			if (!autoChecked) {
				autoChecked = true;
				api('check').then(function (result) { handle(result, 'sr-checks-error'); });
			}
			return;
		}

		var blocked = false;
		var symbols = { ok: '✓', warn: '!', fail: '✕' };
		var spoken = { ok: 'Passed', warn: 'Warning', fail: 'Problem' };
		checks.forEach(function (check) {
			var item = make('li');
			var icon = make('span', 'sr-icon sr-icon--' + check.status, symbols[check.status] || '?');
			icon.setAttribute('aria-hidden', 'true');
			var text = make('div', 'sr-check-text');
			var title = make('strong', '', check.label);
			title.appendChild(make('span', 'sr-visually-hidden', ' (' + (spoken[check.status] || check.status) + ')'));
			text.appendChild(title);
			text.appendChild(make('span', '', check.message));
			item.appendChild(icon);
			item.appendChild(text);
			list.appendChild(item);
			if (check.status === 'fail') { blocked = true; }
			if (check.confirm) {
				var box = make('div', 'sr-confirm');
				var line = make('div', 'sr-check');
				var input = make('input');
				input.type = 'checkbox';
				input.id = 'sr-confirm-' + check.confirm;
				input.setAttribute('data-confirm', check.confirm);
				input.checked = !!(current.confirm && current.confirm[check.confirm]);
				var label = make('label', '', check.confirm === 'overwrite' ? 'Yes, replace the existing site' : 'I trust this backup; restore it anyway');
				label.htmlFor = input.id;
				input.addEventListener('change', updateStart);
				line.appendChild(input);
				line.appendChild(label);
				box.appendChild(line);
				confirms.appendChild(box);
			}
		});
		el('sr-start').setAttribute('data-blocked', blocked ? '1' : '0');
		updateStart();
	}

	function updateStart() {
		var start = el('sr-start');
		var blocked = start.getAttribute('data-blocked') === '1';
		var boxes = el('sr-confirms').querySelectorAll('input[data-confirm]');
		Array.prototype.forEach.call(boxes, function (box) { if (!box.checked) { blocked = true; } });
		start.disabled = blocked;
	}

	// The current step: its number, and the step object.
	function currentStep(current) {
		var steps = current.steps || [];
		for (var i = 0; i < steps.length; i++) {
			if (steps[i].status === 'running' || steps[i].status === 'failed') {
				return { number: i + 1, count: steps.length, step: steps[i] };
			}
		}
		return { number: 0, count: steps.length, step: null };
	}

	function renderProgress(current) {
		var percent = Math.max(0, Math.min(100, current.percent || 0));
		el('sr-bar-fill').style.width = percent + '%';
		el('sr-bar').setAttribute('aria-valuenow', String(percent));
		el('sr-percent').textContent = percent + '%';
		var at = currentStep(current);
		el('sr-stepline').textContent = at.step ? 'Step ' + at.number + ' of ' + at.count + ': ' + at.step.label : '';
		show('sr-stepline', !!at.step);
		el('sr-progress-label').textContent = current.label || (at.step ? at.step.label + '…' : '');
		el('sr-progress-title').textContent = current.phase === 'failed' ? 'Paused' : WORDS.running;
		var list = el('sr-steps');
		clear(list);
		var symbols = { done: '✓', running: '…', failed: '✕', pending: '' };
		(current.steps || []).forEach(function (step) {
			var item = make('li', 'is-' + step.status);
			var icon = make('span', 'sr-icon sr-icon--' + step.status, symbols[step.status]);
			icon.setAttribute('aria-hidden', 'true');
			item.appendChild(icon);
			item.appendChild(make('span', '', step.label));
			item.appendChild(make('span', 'sr-visually-hidden', ' (' + step.status + ')'));
			list.appendChild(item);
		});
		tick();
	}

	// Once a second: elapsed time, last saved progress, and how long the page has been waiting.
	function tick() {
		var now = serverNow();
		var meta = el('sr-meta');
		if (state && state.started && (state.phase === 'running' || state.phase === 'failed')) {
			var bits = [state.phase === 'failed' ? 'Started ' + duration(now - state.started) + ' ago' : 'Running for ' + duration(now - state.started)];
			if (state.saved) { bits.push('progress saved ' + duration(now - state.saved) + ' ago'); }
			meta.textContent = bits.join(' · ');
			meta.hidden = false;
		} else {
			meta.hidden = true;
		}

		var wait = el('sr-wait');
		var text = '';
		var waited = pending ? (Date.now() - pending.since) / 1000 : 0;
		if (busySince) {
			var busy = (Date.now() - busySince) / 1000;
			text = 'The server is still finishing a step that was started earlier (for example before this page was reloaded). Waiting ' + duration(busy) + '; the page carries on by itself as soon as the server is free.';
			if (Math.floor(busy / 60) > busyBeat) {
				busyBeat = Math.floor(busy / 60);
				localLog('The server is still busy with a step that was started earlier (' + duration(busy) + ').');
			}
		} else if (pending && waited > 5) {
			if (pending.action === 'run') {
				text = 'Still working… ' + duration(waited) + (waited < 60 ? ' on this part of the ' + WORDS.what + ' (a part usually takes up to 20 s).' : '. This part takes longer than usual; the page waits up to ' + duration(pending.limit) + ', then asks again.');
			} else {
				text = 'Waiting for the server: ' + duration(waited) + ' (the page waits up to ' + pending.limit + ' s).';
			}
		}
		wait.textContent = text;
		wait.hidden = !text || !state || state.phase !== 'running';
		if (!busySince) { busyBeat = 0; }

		// A heartbeat in the log while a request is out, so a copied log shows the page was waiting.
		if (pending && Math.floor(waited / 30) > pending.beats) {
			pending.beats = Math.floor(waited / 30);
			localLog('Still waiting for the answer to "' + pending.action + '" (' + duration(waited) + ').');
		}

		var loading = el('sr-loading-wait');
		if (loading && !el('sr-loading').hidden && pending && Date.now() - pending.since > 3000) {
			loading.textContent = 'Waiting for the server: ' + duration((Date.now() - pending.since) / 1000) + '…';
		}
	}

	/*
	 * Keeps the page going when the browser paused it: a request whose timer
	 * didn't fire (timers stop in sleeping or frozen background tabs) is given
	 * up, and a restore that is running while the page asks for nothing is
	 * continued.
	 */
	function watchdog() {
		var waited = pending ? (Date.now() - pending.since) / 1000 : 0;
		if (pending && waited > pending.limit + 10) {
			localLog('The browser paused this page (for example while the tab was in the background), so it stopped waiting for "' + pending.action + '".', 'error');
			pending.expire();
			return;
		}
		var idle = state && state.phase === 'running' && !looping && !pending && !crashed && !busySince && !el('sr-progress').hidden && el('sr-error').hidden;
		if (!idle) {
			idleSince = 0;
			return;
		}
		// Idle for two checks in a row, and not again within 10 seconds.
		if (!idleSince) {
			idleSince = Date.now();
			return;
		}
		if (Date.now() - idleSince < 1500 || Date.now() - revived < 10000) { return; }
		idleSince = 0;
		revived = Date.now();
		localLog('The page wasn\'t asking the server for the next part; continuing.');
		loop();
	}

	function renderError(error, canRetry) {
		el('sr-error-title').textContent = error.label ? 'This step stopped: ' + error.label : 'Something went wrong';
		el('sr-error-message').textContent = error.message || 'Unknown error.';
		el('sr-error-hint').textContent = error.hint || '';
		show('sr-error-detail', false);
		show('sr-retry', canRetry);
		show('sr-restart', canRetry);
		show('sr-again', false);
		show('sr-reload', false);
		focus('sr-error-title');
	}

	// A request failed for good, or the page itself failed: say why, offer a way on.
	function failure(info, again, reload) {
		var keep = state && (state.phase === 'running' || state.phase === 'failed') ? ['sr-summary', 'sr-progress', 'sr-error'] : (state ? ['sr-summary', 'sr-error'] : ['sr-error']);
		only(keep);
		el('sr-error-title').textContent = info.title;
		el('sr-error-message').textContent = info.message || '';
		el('sr-error-hint').textContent = info.hint || '';
		el('sr-error-detail').textContent = info.detail || '';
		show('sr-error-detail', !!info.detail);
		show('sr-retry', false);
		show('sr-restart', false);
		againAction = again ? again.action : null;
		show('sr-again', !!again);
		if (again) { el('sr-again').textContent = again.label; }
		show('sr-reload', !!reload);
		el('sr-log').open = true;
		focus('sr-error-title');
	}

	function pageError(error) {
		if (crashed) { return; }
		crashed = true;
		var text = error && error.message ? error.message : String(error || 'Unknown error');
		localLog('Script error: ' + text, 'error');
		try {
			failure({ title: 'This page ran into a problem', message: text, hint: 'Reload the page: the ' + WORDS.what + ' keeps its progress on the server. If it happens again, copy the log and contact support.' }, null, true);
		} catch (e) {
			notice('This page ran into a problem (' + text + '). Reload the page.');
		}
	}

	function renderDone(done) {
		rememberKey('');
		forgetLines();
		el('sr-done-title').textContent = WORDS.done || 'Done';
		// Files that couldn't be written, and other warnings, are in the log: open it.
		if (done.failed || done.warnings) { el('sr-log').open = true; }
		if (MODE === 'recovery') {
			el('sr-done-text').textContent = done.failed ? 'The restore has finished, but some files are missing or still the old ones. The log below lists them.' : 'The files of the backup are in place. The database wasn\'t changed.';
		} else {
			el('sr-done-text').textContent = done.failed ? 'The restore has finished and maintenance mode is off, but some files are missing or still the old ones. The log below lists them.' : 'The backup has been restored and maintenance mode is off.';
		}
		var notes = el('sr-done-notes');
		clear(notes);
		(done.notes || []).forEach(function (note) { notes.appendChild(make('li', '', note)); });
		var link = el('sr-done-link');
		var url = safeUrl(done.url);
		link.hidden = !url;
		if (url) {
			link.href = url;
			link.textContent = WORDS.link || 'Continue';
		}
		focus('sr-done-title');
	}

	// The work loop: one step slice per request until the phase changes.
	function loop() {
		if (looping) { return; }
		looping = true;
		var failures = 0;
		var step = function () {
			return api('run').then(function (result) {
				var json = result.json || {};
				if (result.status === 409 && json.busy) {
					// Another request (for example from before a reload) is still working:
					// show its saved progress and try again shortly.
					if (!busySince) { busySince = Date.now(); }
					tick();
					return sleep(3000).then(function () { return api('status'); }).then(function (latest) {
						var fresh = latest.json && latest.json.state;
						if (latest.status === 200 && fresh) {
							addLog(fresh.log, fresh.log_next);
							render(fresh);
							if (fresh.phase !== 'running') {
								busySince = 0;
								return null;
							}
						}
						return sleep(2000).then(step);
					});
				}
				busySince = 0;
				if (result.status === 200 && json.state) {
					failures = 0;
					addLog(json.state.log, json.state.log_next);
					render(json.state);
					return json.state.phase === 'running' && !crashed ? step() : null;
				}
				if (terminal(result)) {
					return null;
				}
				if (result.status === 404) {
					failure(explain(result), null, true);
					return null;
				}
				failures++;
				if (failures >= MAX_FAILURES) {
					var info = explain(result);
					info.title = 'The ' + WORDS.what + ' is paused: ' + info.title.charAt(0).toLowerCase() + info.title.slice(1);
					failure(info, { label: 'Try again', action: function () { show('sr-error', false); only(['sr-summary', 'sr-progress']); loop(); } });
					return null;
				}
				var delay = Math.min(30000, 2000 * failures);
				localLog('Trying again in ' + Math.round(delay / 1000) + ' s (attempt ' + (failures + 1) + ' of ' + MAX_FAILURES + ').');
				return sleep(delay).then(step);
			});
		};
		step().then(function () { looping = false; tick(); }, function (error) { looping = false; pageError(error); });
	}

	// The first request: the current state. Retries by itself when the server
	// can't be reached; otherwise explains what went wrong.
	function load(attempt) {
		attempt = attempt || 1;
		var waiting = el('sr-loading-wait');
		if (waiting) { waiting.textContent = attempt > 1 ? 'Loading the current status (attempt ' + attempt + ' of 3)…' : 'Loading the current status…'; }
		return api('status').then(function (result) {
			if ((result.status === 200 && result.json && result.json.state) || terminal(result)) {
				handle(result, '');
				return;
			}
			var temporary = result.network || result.status === 502 || result.status === 503 || result.status === 504;
			if (attempt < 3 && temporary) {
				return sleep(attempt * 2500).then(function () { return load(attempt + 1); });
			}
			if (result.json && result.json.state) { addLog(result.json.state.log, result.json.state.log_next); }
			var info = explain(result);
			info.title = 'The ' + WORDS.what + ' status couldn\'t be loaded: ' + info.title.charAt(0).toLowerCase() + info.title.slice(1);
			failure(info, { label: 'Try again', action: function () { show('sr-error', false); show('sr-loading', true); load(1); } });
		});
	}

	// Errors of this page's own script (not of scripts others add to it).
	window.addEventListener('error', function (event) {
		if (!event || !(event.error || event.message)) { return; }
		if (event.filename && event.filename.split('#')[0] !== window.location.href.split('#')[0]) { return; }
		pageError(event.error || { message: event.message });
	});
	window.addEventListener('unhandledrejection', function (event) {
		if (event && event.reason instanceof Error) { pageError(event.reason); }
	});

	// Events.
	el('sr-select-form').addEventListener('submit', function (event) {
		event.preventDefault();
		if (!chosen) { return; }
		var picked = Array.prototype.map.call(el('sr-select-components').querySelectorAll('input:checked'), function (box) { return box.value; });
		if (!picked.length) { fieldError('sr-select-error', 'Choose at least one part to restore.'); return; }
		var button = this.querySelector('button[type="submit"]');
		button.disabled = true;
		autoChecked = true;
		api('select', {
			backup: chosen.id,
			components: picked,
			delete_extra: el('sr-select-extra').checked,
			password: el('sr-select-password').value,
			confirm_unverified: false
		}).then(function (result) {
			button.disabled = false;
			el('sr-select-password').value = '';
			if (handle(result, 'sr-select-error', true)) { focus('sr-checks-title'); }
		});
	});
	el('sr-select-back').addEventListener('click', function () {
		chosen = null;
		only(['sr-choose']);
	});

	el('sr-start').addEventListener('click', function () {
		var confirm = {};
		Array.prototype.forEach.call(el('sr-confirms').querySelectorAll('input[data-confirm]'), function (box) {
			confirm[box.getAttribute('data-confirm')] = box.checked;
		});
		var button = this;
		button.disabled = true;
		fieldError('sr-checks-error', '');
		api('start', { confirm: confirm }).then(function (result) {
			if (handle(result, 'sr-checks-error', true)) {
				return;
			}
			// The start may have worked although its answer got lost: look again.
			if (result.timeout || result.network || result.status >= 500) {
				return api('status').then(function (latest) {
					if (latest.status === 200 && latest.json && latest.json.state && latest.json.state.phase !== 'ready') {
						handle(latest, 'sr-checks-error');
					} else {
						updateStart();
					}
				});
			}
			updateStart();
		});
	});
	el('sr-recheck').addEventListener('click', function () {
		var button = this;
		button.disabled = true;
		api('check').then(function (result) {
			button.disabled = false;
			handle(result, 'sr-checks-error');
		});
	});
	el('sr-back').addEventListener('click', function () {
		api('back').then(function (result) { handle(result, 'sr-checks-error'); });
	});
	el('sr-cancel').addEventListener('click', function () {
		if (!window.confirm('Cancel the restore? Nothing has been changed yet.')) { return; }
		api('cancel').then(function (result) {
			var url = safeUrl(result.json && result.json.url);
			if (result.status === 200 && url) {
				window.location.href = url;
			} else if (result.status === 200) {
				message('The restore was cancelled', 'You can close this page.');
			} else {
				var info = explain(result);
				fieldError('sr-checks-error', info.message + ' ' + info.hint);
			}
		});
	});
	function retryStep(restart) {
		show('sr-retry', false);
		show('sr-restart', false);
		api('retry', { restart: restart }).then(function (result) {
			if (!handle(result, '')) {
				show('sr-retry', true);
				show('sr-restart', true);
			}
		});
	}
	el('sr-retry').addEventListener('click', function () { retryStep(false); });
	el('sr-restart').addEventListener('click', function () { retryStep(true); });
	el('sr-again').addEventListener('click', function () {
		var action = againAction;
		againAction = null;
		if (action) { action(); }
	});
	el('sr-reload').addEventListener('click', function () { window.location.reload(); });
	document.addEventListener('click', function (event) {
		var link = event.target && event.target.closest ? event.target.closest('a[href="#sr-help"]') : null;
		if (link) {
			event.preventDefault();
			var help = el('sr-help');
			help.scrollIntoView({ block: 'start' });
			help.focus();
		}
	});
	el('sr-log-copy').addEventListener('click', function () {
		var text = el('sr-log-text').textContent;
		var button = this;
		var done = function () { button.textContent = 'Copied'; window.setTimeout(function () { button.textContent = 'Copy the log'; }, 2000); };
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, function () { window.getSelection().selectAllChildren(el('sr-log-text')); });
		} else {
			window.getSelection().selectAllChildren(el('sr-log-text'));
		}
	});

	// Start.
	window.setInterval(function () { tick(); watchdog(); }, 1000);
	document.addEventListener('visibilitychange', function () {
		if (!document.hidden) { tick(); watchdog(); }
	});
	earlierLines();
	localLog('Opened ' + new Date().toLocaleString() + '.');
	key = readKey();
	load();
}());
JS;
	}
}
