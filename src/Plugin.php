<?php

namespace georgecstead\preorderslots;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\web\twig\variables\CraftVariable;
use georgecstead\preorderslots\models\Settings;
use georgecstead\preorderslots\variables\PreorderSlotsVariable;
use yii\base\Event;

/**
 * Preorder Slots — lightweight pickup/delivery slot picker for bakeries and
 * local shops, without Craft Commerce. Renders an accessible preorder form
 * from Twig, generates slots from opening hours with lead-time, blackout,
 * horizon and per-slot capacity rules, and hands the visitor a
 * WhatsApp/email-ready enquiry summary. No data leaves the site and no
 * visitor data is stored: booked counts are supplied by the template.
 */
class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = false;

    public static function config(): array
    {
        return ['components' => []];
    }

    public function init(): void
    {
        parent::init();

        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            static function (Event $event): void {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('preorderSlots', PreorderSlotsVariable::class);
            }
        );
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate(
            'preorder-slots/settings',
            ['settings' => $this->getSettings()]
        );
    }
}
