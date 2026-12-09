<?php

namespace authentiqagency\nextrevalidate;

use authentiqagency\nextrevalidate\models\Settings;
use authentiqagency\nextrevalidate\services\Revalidator;
use authentiqagency\nextrevalidate\utilities\RevalidateUtility;
use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\ElementEvent;
use craft\events\MoveElementEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\queue\Queue;
use craft\services\Elements;
use craft\services\ProjectConfig;
use craft\services\Structures;
use craft\services\Utilities;
use yii\base\Event;
use yii\queue\ExecEvent;

/**
 * Next.js Revalidate
 *
 * Tells the Next.js frontend to refresh its ISR cache whenever content changes:
 * saving, deleting and restoring any element (entries, navigation nodes,
 * assets, categories, globals …), moving elements in a structure (page tree,
 * navigation order), URI changes of descendants and project config changes.
 *
 * Env (in the Craft .env):
 *   REVALIDATE_URL          e.g. https://example.ch/api/revalidate
 *   CRAFT_REVALIDATE_TOKEN  same value as CRAFT_REVALIDATE_TOKEN in Vercel
 * Without both the plugin does nothing (e.g. local development).
 *
 * @property-read Revalidator $revalidator
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = false;

    public static function config(): array
    {
        return [
            'components' => [
                'revalidator' => Revalidator::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerUtility();

        // Listeners are cheap, but skip them entirely when nothing would be
        // sent anyway (e.g. local development without the env variables).
        if (!$this->revalidator->isConfigured()) {
            return;
        }

        $this->registerContentEvents();
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    private function registerContentEvents(): void
    {
        $onElement = function(ElementEvent $event) {
            $this->revalidator->collect($event->element);
        };

        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $onElement);
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, $onElement);
        Event::on(Elements::class, Elements::EVENT_AFTER_RESTORE_ELEMENT, $onElement);
        // Children get new URIs when a parent's slug changes
        Event::on(Elements::class, Elements::EVENT_AFTER_UPDATE_SLUG_AND_URI, $onElement);

        if (defined(Elements::class . '::EVENT_AFTER_DELETE_FOR_SITE')) {
            Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_FOR_SITE, $onElement);
        }

        // Moving in a structure (page tree, navigation order). Element's own
        // event fires in every Craft 5 version. Structures::EVENT_AFTER_MOVE_ELEMENT
        // is deprecated since 5.9 and no longer fired, so it's not relied on;
        // EVENT_AFTER_UPDATE_ELEMENT / EVENT_AFTER_INSERT_ELEMENT (5.9+) are
        // added as a second net. Duplicates are merged by the change set.
        Event::on(Element::class, Element::EVENT_AFTER_MOVE_IN_STRUCTURE, function(Event $event) {
            $this->revalidator->collect($event->sender);
        });

        foreach (['EVENT_AFTER_UPDATE_ELEMENT', 'EVENT_AFTER_INSERT_ELEMENT'] as $name) {
            if (defined(Structures::class . '::' . $name)) {
                Event::on(Structures::class, constant(Structures::class . '::' . $name), function(MoveElementEvent $event) {
                    $this->revalidator->collect($event->element);
                });
            }
        }

        // Settings, sections, sites … may change URLs anywhere
        Event::on(ProjectConfig::class, ProjectConfig::EVENT_AFTER_APPLY_CHANGES, function() {
            $this->revalidator->collectEverything();
        });

        // Queue workers can run many jobs in one process (e.g. queue/listen):
        // send after each job instead of only when the process ends.
        $flushQueue = function(ExecEvent $event) {
            $this->revalidator->flush(Revalidator::SOURCE_REQUEST);
        };
        Event::on(Queue::class, Queue::EVENT_AFTER_EXEC, $flushQueue);
        Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, $flushQueue);
    }

    private function registerUtility(): void
    {
        Event::on(Utilities::class, Utilities::EVENT_REGISTER_UTILITIES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = RevalidateUtility::class;
        });
    }
}
