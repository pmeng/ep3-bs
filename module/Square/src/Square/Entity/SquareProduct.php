<?php

namespace Square\Entity;

use Base\Entity\AbstractEntity;

class SquareProduct extends AbstractEntity
{

    protected $spid;
    protected $sid;
    protected $priority;
    protected $date_start;
    protected $date_end;
    protected $name;
    protected $description;
    protected $options;
    protected $per_hour;
    protected $price;
    protected $rate;
    protected $gross;
    protected $locale;

    public function isHourly(): bool
    {
        return (bool) $this->get('per_hour', 0);
    }

    public function isAvailableOn(\DateTime $date): bool
    {
        $day = $date->format('Y-m-d');
        return (! $this->get('date_start') || $day >= $this->get('date_start'))
            && (! $this->get('date_end') || $day <= $this->get('date_end'));
    }

    /** Calculate equipment cost for the booked time, excluding overnight closures. */
    public function getNetHourlyCents(?\DateTime $date = null): ?int
    {
        if (!$this->isHourly()) return null;
        $price=$this->priceOn($date)*(int)$this->getExtra('amount',1);
        return $this->need('gross') ? (int)round($price*100/(100+$this->need('rate'))) : $price;
    }

    public function priceOn(?\DateTime $date = null): int
    {
        $day = ($date ?? new \DateTime())->format('Y-m-d');
        $price = (int) $this->need('price');
        $schedule = $this->getExtra('price-schedule', []);
        ksort($schedule);
        foreach ($schedule as $from => $cents) {
            if ($from > $day) break;
            $price = (int) $cents;
        }
        return $price;
    }

    /** Separate hourly positions by booking day, retaining the total rounding. */
    public function getBillPositions(\DateTime $start, \DateTime $end, Square $square): array
    {
        if (!$this->isHourly()) return [[$this->getBillData($start, $end, $square), null]];
        $positions = [];
        $day = (clone $start)->setTime(0, 0);
        $rawTotal = 0;
        $roundedTotal = 0;
        while ($day <= $end) {
            $opening = new \DateTime($day->format('Y-m-d') . ' ' . $square->need('time_start'), $day->getTimezone());
            $closing = new \DateTime($day->format('Y-m-d') . ' ' . $square->need('time_end'), $day->getTimezone());
            $a = max($start, $opening);
            $b = min($end, $closing);
            if ($a < $b) {
                $data = $this->getBillData($a, $b, $square);
                $rawTotal += $this->priceOn($a) * (int)$this->needExtra('amount') * $data['time'] / 3600
                    * ($this->need('gross') ? 1 : 1 + $this->need('rate') / 100);
                $next = (int)round($rawTotal);
                $data['price'] = $next - $roundedTotal;
                $roundedTotal = $next;
                $data['service_start'] = $a->format('Y-m-d H:i:s');
                $data['service_end'] = $b->format('Y-m-d H:i:s');
                $positions[] = [$data, $this->getNetHourlyCents($a)];
            }
            $day->modify('+1 day');
        }
        return $positions;
    }

    public function getBillData(\DateTime $start, \DateTime $end, Square $square): array
    {
        $amount = (int) $this->needExtra('amount');
        $price = $this->priceOn($start) * $amount;
        $time = null;
        $gross = $this->need('gross');

        if ($this->isHourly()) {
            $day = (clone $start)->setTime(0, 0);
            $lastDay = (clone $end)->setTime(0, 0);
            $time = 0;
            $price = 0;
            while ($day <= $lastDay) {
                $opening = new \DateTime($day->format('Y-m-d') . ' ' . $square->need('time_start'), $day->getTimezone());
                $closing = new \DateTime($day->format('Y-m-d') . ' ' . $square->need('time_end'), $day->getTimezone());
                $seconds = max(0, min($end->getTimestamp(), $closing->getTimestamp()) - max($start->getTimestamp(), $opening->getTimestamp()));
                $time += $seconds;
                $price += $this->priceOn($day) * $amount * $seconds / 3600;
                $day->modify('+1 day');
            }
        }
        if (! $gross) {
            $price *= 1 + $this->need('rate') / 100;
        }
        $gross = 1;

        return [
            'description' => $this->need('name'),
            'quantity' => $this->isHourly() ? null : $amount,
            'time' => $time,
            'price' => (int) round($price),
            'rate' => $this->need('rate'),
            'gross' => $gross,
        ];
    }

}