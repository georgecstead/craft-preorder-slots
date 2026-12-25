<?php

namespace georgecstead\preorderslots\models;

use craft\base\Model;
use georgecstead\preorderslots\services\SlotPlanner;

/**
 * Preorder Slots settings, edited in Settings → Plugins → Preorder Slots.
 *
 * Opening hours are stored as JSON so agencies can version them in project
 * config without a custom element type. Everything is validated on save
 * through SlotPlanner::validateConfig(), the same rules the widget uses.
 */
class Settings extends Model
{
    public string $businessName = '';
    public string $currencySymbol = '$';
    public string $whatsappNumber = '';
    public string $contactEmail = '';
    public int $slotMinutes = 30;
    public float $leadTimeHours = 4.0;
    public int $horizonDays = 14;
    public int $capacityPerSlot = 4;
    public bool $pickupEnabled = true;
    public bool $deliveryEnabled = true;
    public float $deliveryFee = 3.50;
    public float $deliveryFreeOver = 30.0;
    public float $minOrderAmount = 0.0;

    /** @var string JSON object {mon..sun: {open, close}|null} */
    public string $hoursJson = '{"mon":{"open":"08:00","close":"16:00"},"tue":{"open":"08:00","close":"16:00"},"wed":{"open":"08:00","close":"16:00"},"thu":{"open":"08:00","close":"16:00"},"fri":{"open":"08:00","close":"16:00"},"sat":{"open":"08:00","close":"14:00"},"sun":null}';

    /** @var string One blackout date per line, YYYY-MM-DD */
    public string $blackoutDates = '';

    public function rules(): array
    {
        return [
            [['currencySymbol'], 'required'],
            [['slotMinutes'], 'integer', 'min' => 5, 'max' => 480],
            [['leadTimeHours'], 'number', 'min' => 0],
            [['horizonDays', 'capacityPerSlot'], 'integer', 'min' => 1],
            [['deliveryFee', 'deliveryFreeOver', 'minOrderAmount'], 'number', 'min' => 0],
            [['pickupEnabled', 'deliveryEnabled'], 'boolean'],
            [['contactEmail'], 'email', 'skipOnEmpty' => true],
            [['hoursJson'], 'validateHoursJson'],
            [['blackoutDates'], 'validateBlackoutDates'],
            [['pickupEnabled'], 'validateFulfilment'],
        ];
    }

    public function validateHoursJson(string $attribute): void
    {
        $decoded = json_decode($this->hoursJson, true);
        if (!is_array($decoded)) {
            $this->addError($attribute, 'Opening hours must be a JSON object keyed by weekday (mon, tue, wed, thu, fri, sat, sun).');
            return;
        }
        // Reuse the planner's rules so CP validation and widget behaviour
        // can never drift apart (slot length dividing each window, etc.).
        $config = $this->toConfig();
        foreach (SlotPlanner::validateConfig($config) as $error) {
            if (!str_contains($error, 'Enable pickup')) {
                $this->addError($attribute, $error);
            }
        }
    }

    public function validateFulfilment(string $attribute): void
    {
        if (!$this->pickupEnabled && !$this->deliveryEnabled) {
            $this->addError($attribute, 'Enable pickup, delivery, or both.');
        }
    }

    public function validateBlackoutDates(string $attribute): void
    {
        foreach ($this->blackoutDateList() as $date) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $this->addError($attribute, '"' . $date . '" is not a YYYY-MM-DD date.');
            }
        }
    }

    /** @return list<string> */
    public function blackoutDateList(): array
    {
        $lines = preg_split('/\R/', $this->blackoutDates) ?: [];
        return array_values(array_filter(array_map('trim', $lines)));
    }

    /** Config array consumed by SlotPlanner and the frontend widget. */
    public function toConfig(): array
    {
        return [
            'businessName' => $this->businessName,
            'currencySymbol' => $this->currencySymbol,
            'whatsappNumber' => preg_replace('/[^0-9]/', '', $this->whatsappNumber),
            'contactEmail' => $this->contactEmail,
            'slotMinutes' => $this->slotMinutes,
            'leadTimeHours' => $this->leadTimeHours,
            'horizonDays' => $this->horizonDays,
            'capacityPerSlot' => $this->capacityPerSlot,
            'pickupEnabled' => $this->pickupEnabled,
            'deliveryEnabled' => $this->deliveryEnabled,
            'deliveryFee' => $this->deliveryFee,
            'deliveryFreeOver' => $this->deliveryFreeOver,
            'minOrderAmount' => $this->minOrderAmount,
            'hours' => json_decode($this->hoursJson, true) ?: [],
            'blackoutDates' => $this->blackoutDateList(),
        ];
    }
}
