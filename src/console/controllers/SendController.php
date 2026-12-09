<?php

namespace authentiqagency\nextrevalidate\console\controllers;

use authentiqagency\nextrevalidate\Plugin;
use authentiqagency\nextrevalidate\services\Revalidator;
use craft\console\Controller;
use craft\helpers\Console;
use yii\console\ExitCode;

/**
 * php craft next-revalidate/send
 * Refreshes every page of the frontend right away.
 */
class SendController extends Controller
{
    public function actionIndex(): int
    {
        $plugin = Plugin::getInstance();

        if (!$plugin->getSettings()->isConfigured()) {
            $this->stderr("Not configured: set REVALIDATE_URL and CRAFT_REVALIDATE_TOKEN.\n", Console::FG_RED);

            return ExitCode::CONFIG;
        }

        if ($plugin->revalidator->sendEverything(Revalidator::SOURCE_MANUAL)) {
            $this->stdout("All pages refreshed.\n", Console::FG_GREEN);

            return ExitCode::OK;
        }

        $this->stderr("The frontend could not be reached, see: php craft next-revalidate/status\n", Console::FG_RED);

        return ExitCode::UNSPECIFIED_ERROR;
    }
}
