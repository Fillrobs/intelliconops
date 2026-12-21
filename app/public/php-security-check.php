<?php
/**
 * Temporary PHP Security Checker — 21 October 2026 advisories
 * CVE-2026-109618 and CVE-2026-109619
 *
 * DEPLOYMENT
 * 1. Set PHP_AUDIT_ACCESS_KEY to a unique, random secret of 24+ characters
 *    in the PHP web process environment. Do not commit the access key.
 * 2. Deploy this file in the PHP-served public directory of each application.
 * 3. Open it via HTTPS and enter the access key in the form.
 * 4. DELETE this file from production as soon as you have completed the audit.
 *
 * IMPORTANT: This is a passive, version-based check. It does not exploit/test the
 * vulnerabilities or prove your site is uncompromised. Vendor-maintained systems
 * may backport fixes without changing PHP_VERSION. Check vendor advisories.
 */

// The checker remains unavailable until a deployment-specific key is configured.
const LOCAL_ACCESS_KEY = 'REPLACE_WITH_A_UNIQUE_RANDOM_SECRET';

// No sensitive values, phpinfo(), or filesystem paths are sent to the browser.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Content-Type: text/html; charset=UTF-8');

function h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function configValue($name)
{
    $value = ini_get($name);

    return $value === false ? 'Not available' : (string) $value;
}

function onOff($name)
{
    $value = ini_get($name);
    if ($value === false) {
        return 'Not available';
    }

    return in_array(strtolower(trim((string) $value)), ['1', 'on', 'yes', 'true'], true)
        ? 'Enabled'
        : 'Disabled';
}

$envKey = getenv('PHP_AUDIT_ACCESS_KEY');
$key = is_string($envKey) && $envKey !== '' ? $envKey : LOCAL_ACCESS_KEY;
$isConfigured = strlen($key) >= 24 && strpos($key, 'REPLACE_WITH_') !== 0;

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$submittedKey = isset($_POST['audit_key']) && is_string($_POST['audit_key'])
    ? $_POST['audit_key']
    : '';
$authorised = $isConfigured && $method === 'POST'
    && hash_equals($key, $submittedKey);
$invalidLogin = $method === 'POST' && ! $authorised && $isConfigured;

if (! $isConfigured) {
    http_response_code(503);
} elseif ($invalidLogin) {
    http_response_code(403);
}

// Confirmed upstream fixes, released 2026-10-21: https://www.php.net/
$fixedVersions = [
    '8.2' => '8.2.35',
    '8.3' => '8.3.36',
    '8.4' => '8.4.27',
    '8.5' => '8.5.12',
];
$branch = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
$fixedVersion = isset($fixedVersions[$branch]) ? $fixedVersions[$branch] : null;
$state = 'unknown';
$status = 'VENDOR VERIFICATION REQUIRED';
$description = 'This PHP branch is not covered by the listed upstream fixes. Check the vendor release and security advisory.';
$nextAction = 'Confirm with the operating-system or hosting provider that both 21 October 2026 vulnerabilities are patched.';

if ($fixedVersion !== null) {
    if (version_compare(PHP_VERSION, $fixedVersion, '>=')) {
        $state = 'fixed';
        $status = 'UPSTREAM FIX INCLUDED';
        $description = 'This PHP runtime is at or above the official fixed release for its branch.';
        $nextAction = 'No additional runtime update is indicated for these two CVEs. Continue normal security maintenance.';
    } else {
        $state = 'outdated';
        $status = 'BELOW UPSTREAM FIX';
        $description = 'This version predates the upstream fix. The runtime may be vulnerable unless your vendor has backported the patches.';
        $nextAction = 'Update the PHP web runtime or verify an explicit vendor backport for both CVEs.';
    }
} elseif (PHP_MAJOR_VERSION < 8 || (PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION <= 1)) {
    $state = 'unsupported';
    $status = 'UNSUPPORTED UPSTREAM BRANCH';
    $description = 'PHP 8.1 and older have no official maintained PHP-project release for these vulnerabilities. Vendor backports may exist.';
    $nextAction = 'Prioritise upgrading to a supported PHP release, or obtain explicit vendor confirmation of a backport.';
}

$sapi = php_sapi_name();
$sapiNote = $sapi === 'apache2handler'
    ? 'Apache mod_php: PHP maintainers describe this as the highest-risk mode for this incident.'
    : 'This runtime can still be affected: the PHP advisory covers all PHP web-request execution modes.';

$displayErrors = onOff('display_errors');
$exposePhp = onOff('expose_php');
$uploadProgress = onOff('session.upload_progress.enabled');
$fatalBacktraces = onOff('fatal_error_backtraces');
$serverLabel = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : 'Current website';
$serverLabel = substr($serverLabel, 0, 120);
$https = ! empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
$httpsNote = $https ? 'Yes at web server' : 'Not confirmed here (may terminate at a reverse proxy)';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PHP Security Checker | Temporary Diagnostic</title>
<style>
    :root { color-scheme: light; --ink: #172033; --muted: #566175; --line: #dfe4ec; --paper: #ffffff; --bg: #f4f6fa; }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--bg); color: var(--ink); font: 15px/1.55 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif; }
    .wrap { max-width: 860px; margin: 42px auto; padding: 0 18px 40px; }
    .eyebrow { text-transform: uppercase; letter-spacing: .13em; font-size: 11px; font-weight: 750; color: #677187; }
    h1 { margin: 7px 0 4px; line-height: 1.18; font-size: clamp(27px,4vw,36px); }
    h2 { font-size: 18px; margin: 0 0 12px; }
    p { margin: 9px 0; }
    .sub { color: var(--muted); margin: 0 0 23px; }
    .panel { background: var(--paper); border: 1px solid var(--line); border-radius: 13px; padding: 23px 25px; margin: 16px 0; }
    .status { border-left: 6px solid #8c97a9; background: #f1f3f7; }
    .status.fixed { border-color: #178049; background: #effaf3; }
    .status.outdated { border-color: #c43b3b; background: #fff2f2; }
    .status.unsupported, .status.unknown { border-color: #ba7b10; background: #fff9e9; }
    .result-title { margin: 5px 0; font-size: 23px; font-weight: 800; }
    .status.fixed .result-title { color: #126738; }
    .status.outdated .result-title { color: #9b2929; }
    .status.unsupported .result-title, .status.unknown .result-title { color: #865609; }
    .label { font-weight: 700; font-size: 12px; color: #5b6679; text-transform: uppercase; letter-spacing: .07em; }
    .value { font-weight: 700; font-size: 19px; margin: 4px 0; word-break: break-word; }
    .grid { display: grid; gap: 14px; grid-template-columns: repeat(2, minmax(0,1fr)); }
    .grid > div { background: #f8fafc; border: 1px solid #ebedf2; border-radius: 9px; padding: 13px 15px; }
    table { width: 100%; border-collapse: collapse; }
    th,td { padding: 11px 0; border-bottom: 1px solid #e9edf3; vertical-align: top; text-align: left; }
    th { color: #596477; font-weight: 600; width: 49%; }
    td { font-weight: 650; overflow-wrap: anywhere; }
    tr:last-child th, tr:last-child td { border-bottom: none; }
    .note { color: var(--muted); font-size: 13px; }
    .warn { color: #a43b2b; font-weight: 700; }
    a { color: #1155a2; }
    label { display: block; font-weight: 650; margin-bottom: 8px; }
    input[type=password] { width: 100%; border: 1px solid #aeb8c8; border-radius: 8px; padding: 13px; font: inherit; }
    button { background: #182e55; color: #fff; border: none; border-radius: 8px; padding: 12px 17px; margin-top: 14px; font: inherit; font-weight: 700; cursor: pointer; }
    button:hover { background: #274578; }
    .error { background: #fff1f1; color: #922; border-radius: 8px; padding: 12px; }
    .footer { color: #677187; font-size: 13px; margin-top: 22px; }
    @media (max-width: 580px) { .wrap { margin-top: 24px; } .panel { padding: 18px; } .grid { grid-template-columns: 1fr; } }
</style>
</head>
<body>
<main class="wrap">
    <div class="eyebrow">IntelliconAI / Temporary PHP diagnostic</div>
    <h1>PHP Security Checker</h1>
    <p class="sub">Read-only review for CVE-2026-109618 and CVE-2026-109619, published 21 October 2026.</p>

    <?php if (! $isConfigured) { ?>
        <section class="panel status outdated">
            <div class="result-title">SETUP REQUIRED</div>
            <p>Before use, set <code>PHP_AUDIT_ACCESS_KEY</code> to a random secret of at least 24 characters in the PHP web process environment.</p>
            <p>No server information is displayed until access is configured.</p>
        </section>
    <?php } elseif (! $authorised) { ?>
        <section class="panel">
            <h2>Authorised access only</h2>
            <p>Enter the unique temporary access key configured for this deployment. Use HTTPS, and delete the diagnostic after use.</p>
            <?php if ($invalidLogin) { ?><p class="error">The access key was incorrect.</p><?php } ?>
            <form method="post" action="" autocomplete="off">
                <label for="audit_key">Temporary access key</label>
                <input type="password" id="audit_key" name="audit_key" required minlength="24" autocomplete="off" autofocus>
                <button type="submit">Run read-only check</button>
            </form>
        </section>
    <?php } else { ?>
        <section class="panel status <?php echo h($state); ?>">
            <div class="label">Runtime security status</div>
            <div class="result-title"><?php echo h($status); ?></div>
            <p><?php echo h($description); ?></p>
            <p><strong>Recommended action:</strong> <?php echo h($nextAction); ?></p>
            <p class="note">The judgement is based on the PHP runtime version, not an exploit test. A lower version string may still be fixed through a vendor backport.</p>
        </section>

        <section class="panel">
            <h2>Current web runtime</h2>
            <div class="grid">
                <div><div class="label">Site being checked</div><div class="value"><?php echo h($serverLabel); ?></div></div>
                <div><div class="label">Running PHP version</div><div class="value"><?php echo h(PHP_VERSION); ?></div></div>
                <div><div class="label">Minimum upstream fixed release</div><div class="value"><?php echo h($fixedVersion === null ? 'Vendor check required' : $fixedVersion); ?></div></div>
                <div><div class="label">PHP Server API (SAPI)</div><div class="value"><?php echo h($sapi); ?></div></div>
            </div>
            <p class="note"><?php echo h($sapiNote); ?></p>
        </section>

        <section class="panel">
            <h2>Relevant PHP settings</h2>
            <table>
                <tbody>
                <tr><th scope="row">Session upload progress</th><td><?php echo h($uploadProgress); ?></td></tr>
                <?php if ($branch === '8.5') { ?>
                    <tr><th scope="row">Fatal error backtraces</th><td><?php echo h($fatalBacktraces); ?></td></tr>
                <?php } ?>
                <tr><th scope="row">POST request limit</th><td><?php echo h(configValue('post_max_size')); ?></td></tr>
                <tr><th scope="row">Upload file limit</th><td><?php echo h(configValue('upload_max_filesize')); ?></td></tr>
                <tr><th scope="row">PHP memory limit</th><td><?php echo h(configValue('memory_limit')); ?></td></tr>
                <tr><th scope="row">Display PHP errors</th><td><?php echo h($displayErrors); ?></td></tr>
                <tr><th scope="row">Advertise PHP via header</th><td><?php echo h($exposePhp); ?></td></tr>
                <tr><th scope="row">HTTPS at PHP process</th><td><?php echo h($httpsNote); ?></td></tr>
                <tr><th scope="row">Report timestamp (UTC)</th><td><?php echo h(gmdate('Y-m-d H:i:s')); ?></td></tr>
                </tbody>
            </table>
            <?php if ($uploadProgress === 'Enabled') { ?>
                <p class="note"><strong>Session upload progress is enabled.</strong> Turning it off at the server/PHP-FPM configuration level and restarting workers can mitigate confirmed paths for CVE-2026-109619, but does NOT replace patching.</p>
            <?php } ?>
            <?php if ($displayErrors === 'Enabled' || $exposePhp === 'Enabled') { ?>
                <p class="note"><strong>Production hardening:</strong> turn off PHP error display and PHP version disclosure where practical. Neither setting determines whether these CVEs are patched.</p>
            <?php } ?>
            <p class="note">Configuration settings are informational. Their presence, absence or value cannot demonstrate that these memory-safety vulnerabilities are unexploitable.</p>
        </section>

        <section class="panel">
            <h2>Versions released with the fixes</h2>
            <table>
                <thead><tr><th scope="col">PHP branch</th><th scope="col">Upstream fixed release</th></tr></thead>
                <tbody>
                    <?php foreach ($fixedVersions as $releaseBranch => $releaseVersion) { ?>
                        <tr><th scope="row"><?php echo h($releaseBranch); ?></th><td><?php echo h($releaseVersion); ?></td></tr>
                    <?php } ?>
                </tbody>
            </table>
            <p class="note">PHP 8.1 and older have reached upstream end of life. Version checks cannot verify distro-maintained backports or whether an application has already been compromised.</p>
            <p><a href="https://www.php.net/" target="_blank" rel="noopener noreferrer">Read the official PHP security announcement</a></p>
        </section>
        <p class="footer"><strong>After recording your results, delete this file from production.</strong> Avoid leaving security diagnostics on a public website, even when protected by a key.</p>
    <?php } ?>
</main>
</body>
</html>
