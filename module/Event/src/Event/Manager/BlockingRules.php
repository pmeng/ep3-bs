<?php
namespace Event\Manager;

use DateTime;
use Event\Entity\Event;
use RuntimeException;

/** Calendar-only blocking rules, stored independently of bookings/invoices. */
class BlockingRules
{
    const OPTION='service.booking.blocks';

    public static function date($value): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)
            || !(($date=DateTime::createFromFormat('!Y-m-d',$value)) && $date->format('Y-m-d')===$value)) {
            throw new RuntimeException('Ungültiges Datum.');
        }
        return $value;
    }

    public static function normalize(array $input, array $squares): array
    {
        $sid=filter_var($input['sid']??null,FILTER_VALIDATE_INT);
        if ($sid===false || $sid<0 || ($sid && !isset($squares[$sid]))) throw new RuntimeException('Ungültiger Raum.');
        $from=self::date($input['from']??null);
        $to=($input['to']??'')!==''?self::date($input['to']):null;
        if ($to && $to<$from) throw new RuntimeException('Enddatum liegt vor dem Anfang.');
        $start=$input['start']??''; $end=$input['end']??'';
        if (!is_string($start)||!is_string($end)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$start)
            ||!preg_match('/^(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)$/D',$end)||$start>=$end) throw new RuntimeException('Ungültiger Zeitraum.');
        $days=$input['days']??[];
        if (!is_array($days)) throw new RuntimeException('Ungültige Wochentage.');
        $days=array_values(array_unique(array_map('intval',$days)));
        foreach ($days as $day) if ($day<1 || $day>7) throw new RuntimeException('Ungültiger Wochentag.');
        if (!$days) $to=$from; // a single date
        $exceptions=[];
        foreach (preg_split('/[\s,;]+/',trim((string)($input['exceptions']??'')),-1,PREG_SPLIT_NO_EMPTY) as $date) $exceptions[]=self::date($date);
        return ['sid'=>$sid?:null,'from'=>$from,'to'=>$to,'start'=>$start,'end'=>$end,'days'=>$days,'exceptions'=>array_values(array_unique($exceptions))];
    }

    public static function decode($value): array
    {
        $rules=json_decode((string)$value,true);
        return is_array($rules)?$rules:[];
    }

    public static function assertAvailable($manager,int $sid,DateTime $from,DateTime $to): void
    {
        foreach ($manager->getInRange($from,$to) as $event) {
            if (!$event->get('sid') || (int)$event->get('sid')===$sid) throw new RuntimeException('Dieser Zeitraum ist für Buchungen gesperrt.');
        }
    }

    public static function occurrences(array $rules, DateTime $from, DateTime $to): array
    {
        $events=[];
        foreach ($rules as $id=>$rule) {
            $day=max((clone $from)->setTime(0,0),new DateTime($rule['from']));
            while ($day<$to && (!$rule['to'] || $day->format('Y-m-d')<=$rule['to'])) {
                $date=$day->format('Y-m-d');
                if ((!$rule['days'] || in_array((int)$day->format('N'),$rule['days'],true)) && !in_array($date,$rule['exceptions'],true)) {
                    $a=new DateTime($date.' '.$rule['start']);
                    $b=new DateTime($date.' '.$rule['end']);
                    if ($a<$to && $b>$from) {
                        $eid=100000000000+(int)$id*100000000+(int)$day->format('Ymd');
                        $event=new Event(['eid'=>$eid,'sid'=>$rule['sid'],'status'=>'enabled','datetime_start'=>$a->format('Y-m-d H:i:s'),'datetime_end'=>$b->format('Y-m-d H:i:s')]);
                        $event->setMeta('name','Gesperrt');
                        $events[$eid]=$event;
                    }
                }
                $day->modify('+1 day');
            }
        }
        return $events;
    }
}
