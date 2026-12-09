<?php

namespace authentiqagency\nextrevalidate\utilities;

use authentiqagency\nextrevalidate\Plugin;
use Craft;
use craft\base\Utility;

/**
 * Utilities → Next.js Revalidate: configuration status, the latest calls to
 * the frontend and a button to refresh every page right away.
 */
class RevalidateUtility extends Utility
{
    public static function displayName(): string
    {
        return 'Next.js Revalidate';
    }

    public static function id(): string
    {
        return 'next-revalidate';
    }

    public static function icon(): ?string
    {
        return 'arrows-rotate';
    }

    public static function contentHtml(): string
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();

        return Craft::$app->getView()->renderTemplate('next-revalidate/_utility', [
            'configured' => $settings->isConfigured(),
            'problem' => $settings->getProblem(),
            'url' => $settings->getUrl(),
            'hasToken' => $settings->getToken() !== '' && !str_starts_with($settings->getToken(), '$'),
            'log' => $plugin->revalidator->getLog(50),
        ]);
    }
}
