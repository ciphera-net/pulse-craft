<?php

declare(strict_types=1);

/*
 * Save the "Self-hosted server" setting through Craft's own plugins service,
 * for verify.sh, and render the settings screen the way Craft shows it then.
 *
 * Settings -> Plugins -> Pulse Analytics posts to
 * PluginsController::actionSavePluginSettings(), which calls
 * Plugins::savePluginSettings() and, when that returns false, shows the
 * plugin's settings template again with the model's errors. This script calls
 * the same service and renders the same template from the console, so the
 * model's filter and validator and the template's error output all run inside
 * Craft, without a browser or a sign-in.
 *
 *   php /plugin/scripts/settings-check.php <server-value>
 *
 * Run from the Craft project root. Prints one JSON object:
 * {"saved": bool, "errors": [...], "stored": "...", "html": "..."}
 */

use craft\web\View;

if ($argc !== 2) {
    fwrite(STDERR, "usage: settings-check.php <server-value>\n");
    exit(2);
}

require getcwd() . '/bootstrap.php';
require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$plugins = Craft::$app->getPlugins();
$plugin = $plugins->getPlugin('pulse-analytics');

if ($plugin === null) {
    fwrite(STDERR, "REFUSING: the pulse-analytics plugin is not installed and enabled\n");
    exit(1);
}

// The form posts every field, and Craft stores exactly the fields it gets
// (Plugins::savePluginSettings() saves toArray(array_keys($settings))), so the
// other two go along unchanged, as they would from the screen.
$current = $plugin->getSettings();
$saved = $plugins->savePluginSettings($plugin, [
    'domain' => $current->domain,
    'apiOrigin' => $current->apiOrigin,
    'server' => $argv[1],
]);
$settings = $plugin->getSettings();

// A web request writes project config when it ends (ProjectConfig::flush() on
// EVENT_AFTER_REQUEST). This script never runs the application, so it flushes
// the change itself.
if ($saved) {
    Craft::$app->getProjectConfig()->flush();
}

$view = Craft::$app->getView();
$view->setTemplateMode(View::TEMPLATE_MODE_CP);

try {
    $html = $view->renderTemplate('pulse-analytics/settings', ['settings' => $settings]);
} catch (Throwable $e) {
    $html = 'RENDER FAILED: ' . $e->getMessage();
}

echo json_encode([
    'saved' => $saved,
    'errors' => $settings->getErrors('server'),
    'stored' => (string) (Craft::$app->getProjectConfig()->get('plugins.pulse-analytics.settings.server') ?? ''),
    'html' => $html,
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
