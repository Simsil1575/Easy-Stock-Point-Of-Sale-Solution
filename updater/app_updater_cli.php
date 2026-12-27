<?php
/**
 * Interactive CMD dashboard + CLI for POS GitHub updates.
 *
 *   updater_dashboard.bat          — menu mode
 *   php app_updater_cli.php status
 *   php app_updater_cli.php build
 *   php app_updater_cli.php check
 *   php app_updater_cli.php download
 *   php app_updater_cli.php publish --tag=v1.0 [--build] [--draft]
 *   php app_updater_cli.php releases
 *   php app_updater_cli.php apply
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run from the command line (or use updater_dashboard.bat).\n");
    exit(1);
}

date_default_timezone_set('Africa/Harare');

require_once __DIR__ . DIRECTORY_SEPARATOR . 'app_updater_helper.php';

// ---------------------------------------------------------------------------
// Console helpers
// ---------------------------------------------------------------------------

function updCliEnableAnsi(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (DIRECTORY_SEPARATOR === '\\') {
        if (function_exists('sapi_windows_vt100_support') && defined('STDOUT')) {
            @sapi_windows_vt100_support(STDOUT, true);
        }
        @shell_exec('chcp 65001 >nul 2>&1');
    }
}

function updCliColor(string $text, string $code): string
{
    return "\033[" . $code . 'm' . $text . "\033[0m";
}

function updCliTitle(string $text): void
{
    echo updCliColor($text, '1;36') . "\n";
}

function updCliOk(string $text): void
{
    echo updCliColor('  OK  ', '1;32') . $text . "\n";
}

function updCliWarn(string $text): void
{
    echo updCliColor(' WARN ', '1;33') . $text . "\n";
}

function updCliErr(string $text): void
{
    echo updCliColor(' ERR  ', '1;31') . $text . "\n";
}

function updCliHr(): void
{
    echo str_repeat('-', 56) . "\n";
}

function updCliClear(): void
{
    if (DIRECTORY_SEPARATOR === '\\') {
        @system('cls');
    } else {
        @system('clear');
    }
}

function updCliFormatBytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return round($bytes / 1024, 1) . ' KB';
    }
    return round($bytes / 1048576, 2) . ' MB';
}

function updCliPrompt(string $label, ?string $default = null): string
{
    if ($default !== null && $default !== '') {
        echo $label . ' [' . $default . ']: ';
    } else {
        echo $label . ': ';
    }
    $line = fgets(STDIN);
    if ($line === false) {
        return $default ?? '';
    }
    $line = trim($line);
    if ($line === '' && $default !== null) {
        return $default;
    }
    return $line;
}

function updCliConfirm(string $question, bool $defaultYes = false): bool
{
    $hint = $defaultYes ? 'Y/n' : 'y/N';
    $ans = strtolower(updCliPrompt($question . ' (' . $hint . ')', ''));
    if ($ans === '') {
        return $defaultYes;
    }
    return in_array($ans, ['y', 'yes', '1'], true);
}

function updCliPause(): void
{
    echo "\nPress Enter to continue...";
    fgets(STDIN);
}

function updCliTimerStart(): float
{
    return microtime(true);
}

function updCliTimerElapsed(float $startedAt): string
{
    $sec = max(0, microtime(true) - $startedAt);
    if ($sec < 60) {
        return round($sec, 1) . 's';
    }
    return round($sec / 60, 1) . ' min';
}

function updCliBindProgress(): void
{
    appUpdaterSetProgressHandler(static function (string $stage, string $message, ?int $percent): void {
        if ($percent !== null) {
            echo "\r  [" . $stage . '] ' . $message . ' ' . $percent . '%   ';
        } else {
            echo '  [' . $stage . '] ' . $message . "\n";
        }
        if (function_exists('flush')) {
            @flush();
        }
    });
}

function updCliClearProgressLine(): void
{
    echo "\r" . str_repeat(' ', 72) . "\r";
}

function updCliFinishBanner(bool $success, string $title, ?string $detail = null, ?float $startedAt = null): void
{
    updCliClearProgressLine();
    updCliHr();
    if ($success) {
        updCliOk($title);
    } else {
        updCliErr($title);
    }
    if ($detail !== null && $detail !== '') {
        echo '  ' . $detail . "\n";
    }
    if ($startedAt !== null) {
        echo '  Time: ' . updCliTimerElapsed($startedAt) . "\n";
    }
    echo "\n";
}

function updCliParseArgs(array $argv): array
{
    $out = ['command' => '', 'flags' => [], 'params' => []];
    $args = array_slice($argv, 1);
    if ($args === []) {
        return $out;
    }
    if ($args[0] === '--menu' || $args[0] === '-m') {
        $out['command'] = 'menu';
        return $out;
    }
    $out['command'] = strtolower(array_shift($args));
    foreach ($args as $arg) {
        if (strpos($arg, '--') === 0) {
            $pair = explode('=', substr($arg, 2), 2);
            $key = $pair[0];
            $val = $pair[1] ?? true;
            $out['flags'][$key] = $val;
        } else {
            $out['params'][] = $arg;
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Actions
// ---------------------------------------------------------------------------

function updCliShowStatus(bool $verbose = true): void
{
    $s = appUpdaterStatusPayload();
    $pkg = $s['local_package'] ?? [];

    updCliTitle('Update status');
    updCliHr();
    echo 'GitHub repo : ' . ($s['github_owner'] ?? '') . '/' . ($s['github_repo'] ?? '') . "\n";
    echo 'Branch      : ' . ($s['github_branch'] ?? '') . "\n";
    echo 'Private repo: ' . (!empty($s['github_private']) ? 'yes (token required)' : 'no') . "\n";
    $tokenLabel = !empty($s['has_token'])
        ? ('yes — via ' . ($s['token_source'] ?? 'settings'))
        : 'NO — downloads will fail';
    echo 'Token set   : ' . $tokenLabel . "\n";
    if (!empty($s['github_private']) && empty($s['has_token'])) {
        updCliWarn(appUpdaterMissingTokenMessage());
    }
    echo 'Asset name  : ' . ($s['release_asset_name'] ?? 'pos-update.zip') . "\n";
    updCliHr();
    echo 'Installed   : ' . ($s['installed_label'] ?? '') . "\n";
    echo 'Installed at: ' . ($s['installed_at'] !== '' ? $s['installed_at'] : '(unknown)') . "\n";
    echo 'Last check  : ' . ($s['last_check_at'] !== '' ? $s['last_check_at'] : '(never)') . "\n";
    echo 'Remote      : ' . ($s['last_remote_name'] ?? '') . "\n";
    echo 'Update avail: ' . (!empty($s['update_available']) ? 'YES' : 'no') . "\n";
    if (!empty($s['last_remote_has_asset'])) {
        echo 'Remote asset: ' . ($s['last_remote_asset_name'] ?? '') . ' (' . updCliFormatBytes((int) ($s['last_remote_asset_size'] ?? 0)) . ")\n";
    }
    updCliHr();
    if (!empty($pkg['exists'])) {
        echo 'Local zip   : ' . ($pkg['path'] ?? '') . ' — ' . updCliFormatBytes((int) ($pkg['size'] ?? 0));
        if (!empty($pkg['modified'])) {
            echo ' — ' . $pkg['modified'];
        }
        echo "\n";
    } else {
        updCliWarn('Local package not built yet (updater/updates/pos-update.zip).');
    }
    echo 'Repo URL    : ' . ($s['github_repo_url'] ?? '') . "\n";

    if ($verbose) {
        echo "\nProtected DB files: " . implode(', ', $s['protected_files'] ?? []) . "\n";
        echo 'Protected folders: ' . implode(', ', $s['protected_dirs'] ?? []) . "\n";
    }
}

function updCliActionCheck(): int
{
    updCliTitle('Checking GitHub...');
    $remote = appUpdaterCheckRemote();
    if (!$remote['ok']) {
        updCliErr($remote['error'] ?? 'Check failed.');
        return 1;
    }
    updCliOk('Remote: ' . ($remote['name'] ?? '') . ' (' . ($remote['source'] ?? '') . ')');
    if (!empty($remote['tag'])) {
        echo '  Tag: ' . $remote['tag'] . "\n";
    }
    if (!empty($remote['sha'])) {
        echo '  SHA: ' . substr((string) $remote['sha'], 0, 7) . "\n";
    }
    if (!empty($remote['package_source'])) {
        echo '  Package: ' . $remote['package_source'] . "\n";
    }
    $s = appUpdaterStatusPayload();
    if (!empty($s['update_available'])) {
        updCliWarn('An update is available for this installation.');
    } else {
        updCliOk('This installation matches the latest remote version.');
    }
    return 0;
}

function updCliActionBuild(): int
{
    updCliBindProgress();
    $t0 = updCliTimerStart();
    updCliTitle('Building local update zip...');
    $built = appUpdaterBuildLocalPackage();
    if (!$built['ok']) {
        updCliFinishBanner(false, 'BUILD FAILED', $built['error'] ?? 'Build failed.', $t0);
        if (!empty($built['output'])) {
            echo trim($built['output']) . "\n\n";
        }
        return 1;
    }
    $pkg = $built['package'] ?? appUpdaterLocalPackageInfo();
    $detail = ($pkg['path'] ?? 'updater/updates/pos-update.zip') . ' (' . updCliFormatBytes((int) ($pkg['size'] ?? 0)) . ')';
    updCliFinishBanner(true, 'BUILD SUCCESSFUL', $detail, $t0);
    return 0;
}

function updCliActionDownload(): int
{
    updCliBindProgress();
    $t0 = updCliTimerStart();
    updCliTitle('Downloading latest GitHub release…');
    $result = appUpdaterDownloadReleasePackageToLocal(null);
    if (!$result['ok']) {
        updCliFinishBanner(false, 'DOWNLOAD FAILED', $result['error'] ?? 'Download failed.', $t0);
        return 1;
    }
    $pkg = $result['package'] ?? [];
    $remote = $result['remote'] ?? [];
    $detail = ($pkg['path'] ?? 'updater/updates/pos-update.zip') . ' (' . updCliFormatBytes((int) ($pkg['size'] ?? 0)) . ')';
    if (!empty($remote['tag'])) {
        $detail .= ' — release ' . $remote['tag'];
    }
    updCliFinishBanner(true, 'DOWNLOAD SUCCESSFUL', $detail, $t0);
    return 0;
}

function updCliActionBuildUpload(array $flags): int
{
    updCliBindProgress();
    $t0 = updCliTimerStart();
    if (updCliActionBuild() !== 0) {
        return 1;
    }
    echo "\n";

    $tag = trim((string) ($flags['tag'] ?? ''));
    if ($tag === '') {
        $tag = 'v' . date('Y.m.d');
    }
    $name = isset($flags['name']) ? (string) $flags['name'] : $tag;

    updCliTitle('Uploading to GitHub release ' . $tag . '...');
    $result = appUpdaterPublishReleasePackage([
        'tag_name' => $tag,
        'name' => $name,
        'body' => (string) ($flags['body'] ?? 'POS update package (pos-update.zip) built ' . date('c') . '.'),
        'draft' => !empty($flags['draft']),
        'prerelease' => !empty($flags['prerelease']),
    ]);
    if (!$result['ok']) {
        updCliFinishBanner(false, 'UPLOAD FAILED', ($result['error'] ?? 'Upload failed.') . ' Zip is still on disk locally.', $t0);
        updCliWarn('Retry: php app_updater_cli.php publish --tag=' . $tag);
        return 1;
    }
    $rel = $result['release'] ?? [];
    $detail = 'Tag ' . $tag;
    if (!empty($rel['html_url'])) {
        $detail .= ' — ' . $rel['html_url'];
    }
    updCliFinishBanner(true, 'BUILD + UPLOAD SUCCESSFUL', $detail, $t0);
    return 0;
}

function updCliActionPublish(array $flags): int
{
    updCliBindProgress();
    $t0 = updCliTimerStart();
    $tag = trim((string) ($flags['tag'] ?? ''));
    if ($tag === '') {
        updCliErr('Missing --tag= (example: --tag=v1.2.0)');
        return 1;
    }
    $buildFirst = !empty($flags['build']);
    $draft = !empty($flags['draft']);
    $name = isset($flags['name']) ? (string) $flags['name'] : $tag;

    if ($buildFirst) {
        if (updCliActionBuild() !== 0) {
            return 1;
        }
        echo "\n";
        $t0 = updCliTimerStart();
    }

    updCliTitle('Uploading to GitHub release ' . $tag . '...');
    $result = appUpdaterPublishReleasePackage([
        'tag_name' => $tag,
        'name' => $name,
        'body' => (string) ($flags['body'] ?? 'POS update package (pos-update.zip).'),
        'draft' => $draft,
        'prerelease' => !empty($flags['prerelease']),
    ]);
    if (!$result['ok']) {
        updCliFinishBanner(false, 'UPLOAD FAILED', $result['error'] ?? 'Upload failed.', $t0);
        return 1;
    }
    $rel = $result['release'] ?? [];
    $detail = !empty($rel['html_url']) ? (string) $rel['html_url'] : ('Release ' . $tag);
    updCliFinishBanner(true, 'UPLOAD SUCCESSFUL', $detail, $t0);
    return 0;
}

function updCliActionReleases(): int
{
    updCliTitle('Recent GitHub releases');
    $list = appUpdaterListReleases(15);
    if (!$list['ok']) {
        updCliErr($list['error'] ?? 'Could not list releases.');
        return 1;
    }
    $assetName = $list['asset_name'] ?? 'pos-update.zip';
    echo 'Looking for asset: ' . $assetName . "\n\n";
    $rows = $list['releases'] ?? [];
    if ($rows === []) {
        updCliWarn('No releases found.');
        return 0;
    }
    foreach ($rows as $i => $row) {
        $n = $i + 1;
        $flags = [];
        if (!empty($row['draft'])) {
            $flags[] = 'draft';
        }
        if (!empty($row['prerelease'])) {
            $flags[] = 'pre';
        }
        $flagStr = $flags !== [] ? ' [' . implode(',', $flags) . ']' : '';
        $pkg = !empty($row['has_package_asset'])
            ? updCliFormatBytes((int) ($row['asset_size'] ?? 0))
            : 'no ' . $assetName;
        echo sprintf("  %2d. %-20s %s%s\n", $n, $row['tag'] ?? '', $pkg, $flagStr);
        if (!empty($row['published_at'])) {
            echo '      ' . $row['published_at'] . "\n";
        }
    }
    return 0;
}

function updCliActionApply(): int
{
    updCliTitle('Apply update to this installation');
    updCliWarn('App files will be overwritten. Databases (pos.db, etc.), products/, and uploads/ stay protected.');
    if (!updCliConfirm('Continue', false)) {
        echo "Cancelled.\n";
        return 0;
    }

    $remote = appUpdaterCheckRemote();
    if (!$remote['ok']) {
        updCliErr($remote['error'] ?? 'Could not check remote.');
        return 1;
    }

    echo "\nApplying " . ($remote['name'] ?? 'update') . "...\n";
    $result = appUpdaterApplyUpdate($remote);
    if (!$result['ok']) {
        updCliErr($result['error'] ?? 'Update failed.');
        if (!empty($result['errors'])) {
            foreach ($result['errors'] as $e) {
                echo '  - ' . $e . "\n";
            }
        }
        return 1;
    }

    $mode = $result['mode'] ?? 'full';
    updCliOk('Update applied (' . $mode . ').');
    echo '  Copied : ' . (int) ($result['copied'] ?? 0) . "\n";
    echo '  Skipped: ' . (int) ($result['skipped'] ?? 0) . "\n";
    echo '  Failed : ' . (int) ($result['failed'] ?? 0) . "\n";
    return 0;
}

function updCliActionSchema(): int
{
    updCliTitle('Updating database schema to latest...');
    $result = appUpdaterUpdateDatabaseSchema();
    foreach ($result['steps'] ?? [] as $step) {
        $label = ($step['db'] ?? '') . ' / ' . ($step['name'] ?? '');
        if (!empty($step['skipped'])) {
            echo '  skip  ' . $label . "\n";
            continue;
        }
        if (!empty($step['ok'])) {
            updCliOk($label);
        } else {
            updCliErr($label . ' — ' . ($step['error'] ?? 'failed'));
        }
    }
    echo "\n";
    if (!empty($result['ok'])) {
        updCliOk('Schema update finished. Ran ' . (int) ($result['ran'] ?? 0) . ' step(s), skipped ' . (int) ($result['skipped'] ?? 0) . '.');
        return 0;
    }
    updCliErr($result['error'] ?? 'Schema update finished with errors.');
    echo '  Failed: ' . (int) ($result['failed'] ?? 0) . "\n";
    return 1;
}

function updCliActionSettingsInteractive(): void
{
    updCliTitle('GitHub settings');
    $s = appUpdaterLoadSettings();
    echo "Leave blank to keep current value.\n\n";

    $owner = updCliPrompt('GitHub owner', (string) ($s['github_owner'] ?? ''));
    $repo = updCliPrompt('GitHub repo', (string) ($s['github_repo'] ?? ''));
    $branch = updCliPrompt('Default branch', (string) ($s['github_branch'] ?? 'main'));
    $asset = updCliPrompt('Release asset filename', (string) ($s['release_asset_name'] ?? 'pos-update.zip'));
    echo "Private repository: a token with repo read access is required for check/download.\n";
    echo "Token (paste PAT, or leave blank to keep current / use .env GITHUB_TOKEN):\n";
    $tokenLine = updCliPrompt('GitHub token', '');

    $input = [
        'github_owner' => $owner,
        'github_repo' => $repo,
        'github_branch' => $branch,
        'release_asset_name' => $asset,
    ];
    if ($tokenLine !== '' && strtolower($tokenLine) !== 'keep') {
        $input['github_token'] = $tokenLine;
    }

    $saved = appUpdaterSaveDashboardSettings($input);
    if (!$saved['ok']) {
        updCliErr($saved['error'] ?? 'Save failed.');
        return;
    }
    updCliOk('Settings saved to updater/app_updater_settings.json');
}

function updCliDefaultReleaseTag(): string
{
    $s = appUpdaterStatusPayload();
    $tag = trim((string) ($s['last_remote_tag'] ?? ''));
    if ($tag !== '') {
        return $tag;
    }
    return 'v' . date('Y.m.d');
}

function updCliActionPublishInteractive(): void
{
    $tag = updCliDefaultReleaseTag();
    echo "\n";
    echo "Auto-filled upload settings:\n";
    echo "  Tag   : {$tag}\n";
    echo "  Title : {$tag}\n";
    echo "  Build : yes (local zip first)\n";
    echo "  Draft : no\n\n";

    updCliActionPublish([
        'tag' => $tag,
        'name' => $tag,
        'build' => true,
        'draft' => false,
    ]);
}

function updCliActionDownloadInteractive(): void
{
    echo "\n";
    echo "Download settings:\n";
    echo "  Tag : latest published release on GitHub (live lookup)\n\n";
    updCliActionDownload();
}

function updCliShowHeader(): void
{
    $s = appUpdaterStatusPayload();
    updCliClear();
    echo "\n";
    updCliTitle('  Easy Stock POS — Update Dashboard  ');
    echo "\n";
    echo '  ' . ($s['github_owner'] ?? '') . '/' . ($s['github_repo'] ?? '');
    echo '  |  Installed: ' . ($s['installed_label'] ?? '?');
    echo '  |  Token: ' . (!empty($s['has_token']) ? 'yes' : 'no');
    if (!empty($s['update_available'])) {
        echo updCliColor('  |  UPDATE AVAILABLE', '1;33');
    }
    if (!empty($s['github_private']) && empty($s['has_token'])) {
        echo updCliColor('  |  SET GITHUB TOKEN (private repo)', '1;31');
    }
    echo "\n\n";
}

function updCliRunMenu(): int
{
    while (true) {
        updCliShowHeader();
        echo "  [1] Status overview\n";
        echo "  [2] GitHub settings (owner, repo, token)\n";
        echo "  [3] Build local update zip + upload to GitHub\n";
        echo "  [4] Check GitHub for updates\n";
        echo "  [5] List releases\n";
        echo "  [6] Download release zip -> updater\\updates\\pos-update-*.zip\n";
        echo "  [7] Upload local zip to GitHub release\n";
        echo "  [8] Apply update to this installation\n";
        echo "  [9] Update database schema to latest\n";
        echo "  [0] Exit\n\n";

        $choice = updCliPrompt('Choose an option', '');
        switch ($choice) {
            case '1':
                updCliClear();
                updCliShowStatus(true);
                updCliPause();
                break;
            case '2':
                updCliClear();
                updCliActionSettingsInteractive();
                updCliPause();
                break;
            case '3':
                updCliClear();
                $tag = updCliDefaultReleaseTag();
                echo "Auto-filled tag: {$tag}\n\n";
                updCliActionBuildUpload(['tag' => $tag]);
                updCliPause();
                break;
            case '4':
                updCliClear();
                updCliActionCheck();
                updCliPause();
                break;
            case '5':
                updCliClear();
                updCliActionReleases();
                updCliPause();
                break;
            case '6':
                updCliClear();
                updCliActionDownloadInteractive();
                updCliPause();
                break;
            case '7':
                updCliClear();
                updCliActionPublishInteractive();
                updCliPause();
                break;
            case '8':
                updCliClear();
                updCliActionApply();
                updCliPause();
                break;
            case '9':
                updCliClear();
                updCliActionSchema();
                updCliPause();
                break;
            case '0':
            case 'q':
            case 'quit':
            case 'exit':
                echo "\nGoodbye.\n";
                return 0;
            default:
                updCliWarn('Invalid option.');
                updCliPause();
        }
    }
}

// ---------------------------------------------------------------------------
// Entry
// ---------------------------------------------------------------------------

updCliEnableAnsi();

$parsed = updCliParseArgs($argv);
$cmd = $parsed['command'];

if ($cmd === '' || $cmd === 'menu') {
    exit(updCliRunMenu());
}

switch ($cmd) {
    case 'status':
        updCliShowStatus(true);
        exit(0);
    case 'check':
        exit(updCliActionCheck());
    case 'build':
        exit(updCliActionBuild());
    case 'build-upload':
    case 'build_upload':
        exit(updCliActionBuildUpload($parsed['flags']));
    case 'download':
        exit(updCliActionDownload());
    case 'publish':
        exit(updCliActionPublish($parsed['flags']));
    case 'releases':
    case 'list':
        exit(updCliActionReleases());
    case 'apply':
    case 'update':
        exit(updCliActionApply());
    case 'schema':
    case 'schema-update':
    case 'update-schema':
        exit(updCliActionSchema());
    case 'settings':
        updCliActionSettingsInteractive();
        exit(0);
    case 'help':
    case '-h':
    case '--help':
        echo "Usage: php app_updater_cli.php [command] [options]\n\n";
        echo "Commands:\n";
        echo "  (none)|menu     Interactive dashboard\n";
        echo "  status          Show updater status\n";
        echo "  settings        Edit GitHub settings\n";
        echo "  build           Build updater/updates/pos-update-*.zip (+ latest alias)\n";
        echo "  build-upload    Build zip then upload to GitHub (--tag=v1.0 optional)\n";
        echo "  check           Check remote version on GitHub\n";
        echo "  download        Download latest release zip from GitHub\n";
        echo "  publish         Upload zip (--tag= required, --build, --draft)\n";
        echo "  releases        List recent releases\n";
        echo "  apply           Apply latest update to this install\n";
        echo "  schema          Update local DB schema to latest (pos/user/info)\n";
        exit(0);
    default:
        updCliErr('Unknown command: ' . $cmd);
        echo "Run: php app_updater_cli.php help\n";
        exit(1);
}
