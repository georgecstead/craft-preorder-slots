<?php

namespace georgecstead\preorderslots\variables;

use Craft;
use georgecstead\preorderslots\assets\PreorderSlotsAsset;
use georgecstead\preorderslots\Plugin;
use georgecstead\preorderslots\services\SlotPlanner;
use Twig\Markup;

class PreorderSlotsVariable
{
    /** Full plugin config (hours, slot rules, fees) for custom templates. */
    public function config(): array
    {
        return Plugin::getInstance()->getSettings()->toConfig();
    }

    /**
     * Slots for one date, same logic as the frontend widget. Pass the
     * already-booked counts from your own order list so remaining capacity
     * is accurate:
     *
     * {{ craft.preorderSlots.slots('2026-12-27', {'2026-12-27': {'08:00': 2}}) }}
     */
    public function slots(string $date, array $bookedCounts = []): array
    {
        return SlotPlanner::slotsForDate($this->config(), $date, $bookedCounts, date('Y-m-d H:i'));
    }

    /**
     * Bookable dates from today through the horizon, for a date picker.
     *
     * {{ craft.preorderSlots.dates(bookedCounts) }}
     */
    public function dates(array $bookedCounts = []): array
    {
        return SlotPlanner::availableDates($this->config(), $bookedCounts, date('Y-m-d H:i'));
    }

    /**
     * Server-side enquiry validation + delivery fee, same rules as the
     * frontend widget.
     *
     * {{ craft.preorderSlots.enquiry({date: '2026-12-27', slotStart: '08:30',
     *    fulfilment: 'pickup', name: 'Sam', phone: '07700900123',
     *    orderNote: '1 sourdough, 6 croissants', orderAmount: 24,
     *    bookedCounts: bookedCounts}) }}
     */
    public function enquiry(array $input): array
    {
        $input += ['now' => date('Y-m-d H:i')];
        return SlotPlanner::enquiry($this->config(), $input);
    }

    /**
     * Render the preorder slot picker widget.
     * Options: heading, intro, bookedCounts (nested date => slot => count).
     *
     * {{ craft.preorderSlots.render({bookedCounts: bookedCounts}) }}
     */
    public function render(array $options = []): Markup
    {
        $view = Craft::$app->getView();
        $view->registerAssetBundle(PreorderSlotsAsset::class);

        $html = $view->renderTemplate('preorder-slots/widget', [
            'config' => $this->config(),
            'bookedCounts' => $options['bookedCounts'] ?? [],
            'heading' => $options['heading'] ?? 'Preorder for pickup or delivery',
            'intro' => $options['intro'] ?? 'Choose a date and time slot. We will confirm your preorder before you pay.',
            'now' => date('Y-m-d H:i'),
            'idPrefix' => $options['idPrefix'] ?? 'preorder-slots',
        ]);

        return new Markup($html, Craft::$app->charset);
    }
}
