<?php

namespace authentiqagency\nextrevalidate\console\controllers;

use authentiqagency\nextrevalidate\Plugin;
use craft\console\Controller;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * php craft next-revalidate/status
 * Shows whether the plugin is configured and the latest calls.
 */
class StatusController extends Controller
{
    public function actionIndex(): int
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();

        if (!$settings->isConfigured()) {
            $this->stderr("Not configured: set REVALIDATE_URL and CRAFT_REVALIDATE_TOKEN.\n", Console::FG_RED);

            return ExitCode::CONFIG;
        }

        $this->stdout("Active: {$settings->getUrl()}\n\n", Console::FG_GREEN);

        foreach ($plugin->revalidator->getLog(10) as $entry) {
            $this->stdout(sprintf(
                "%s  %s %-4s %-8s #%d  %s (%d ms)\n",
                $entry->dateCreated,
                $entry->success ? 'OK ' : 'ERR',
                $entry->statusCode ?? '-',
                $entry->source,
                $entry->attempt,
                $entry->summary,
                $entry->duration,
            ));
        }

        return ExitCode::OK;
    }
}
