<?php

namespace Booking\Service;

use DateTime;
use PDO;
use RuntimeException;
use Zend\ServiceManager\ServiceLocatorInterface;

class BillingService
{
    const HOURLY_META_KEY = 'billing.net-hourly-rates';
    private PDO $db;
    private $sm;

    public function __construct(ServiceLocatorInterface $sm)
    {
        $this->sm = $sm;
        $connection = $sm->get('Zend\Db\Adapter\Adapter')->getDriver()->getConnection();
        $connection->connect();
        $this->db = $connection->getResource();
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function exec(string $sql, array $params = []): void
    {
        $stmt = $this->db->prepare($sql);
        if (!$stmt->execute($params)) throw new RuntimeException('Abrechnung konnte nicht gespeichert werden.');
    }

    public static function interval(array $reservation): array
    {
        $start = new DateTime($reservation['date'].' '.$reservation['time_start']);
        $time = $reservation['time_end'];
        $end = new DateTime($reservation['date'].' '.(substr($time, 0, 5) === '00:00' ? '24:00:00' : $time));
        return [$start, $end];
    }

    public static function cancellationRules(\Square\Entity\Square $square): array
    {
        return ['free'=>(int)$square->getMeta('billing.cancel.free-hours',48),
            'reduced'=>(int)$square->getMeta('billing.cancel.reduced-hours',24),
            'reduced_rate'=>(int)$square->getMeta('billing.cancel.reduced-rate',0),
            'late_rate'=>(int)$square->getMeta('billing.cancel.late-rate',0)];
    }

    /**
     * The online-cancellation deadline is distinct from the fee schedule.
     * Null disables online cancellation; zero allows it until the start.
     */
    public static function onlineCancellationLeadTime(\Square\Entity\Square $square): ?int
    {
        $range=(int)$square->get('range_cancel');
        if ($range <= 0) return null;
        $rules=self::cancellationRules($square);
        return ($rules['reduced_rate'] || $rules['late_rate']) ? 0 : $range;
    }

    public static function feePercent(int $lead, int $free, int $reduced, int $reducedRate, int $lateRate): int
    {
        if ($lead >= $free * 3600) return 0;
        return $lead >= $reduced * 3600 ? $reducedRate : $lateRate;
    }

    /** Only the union of replacement intervals counts, not their sum. */
    public static function uncovered(int $start, int $end, array $intervals): int
    {
        $segments = [];
        foreach ($intervals as [$a, $b]) {
            $a = max($start, $a); $b = min($end, $b);
            if ($a < $b) $segments[] = [$a, $b];
        }
        sort($segments);
        $covered = 0; $cursor = $start;
        foreach ($segments as [$a, $b]) {
            if ($b > $cursor) $covered += $b - max($a, $cursor);
            $cursor = max($cursor, $b);
        }
        return max(0, $end - $start - $covered);
    }

    private function pricing(array $booking, DateTime $start, DateTime $end): array
    {
        $square = $this->sm->get('Square\Manager\SquareManager')->get($booking['sid']);
        $price = $this->sm->get('Square\Manager\SquarePricingManager')->getFinalPricingInRange(clone $start, clone $end, $square, $booking['quantity']);
        if (!$price) return [];
        return [['description' => $square->get('name'), 'price' => (int)$price['price'], 'rate' => (int)$price['rate'], 'net_hourly_cents'=>$price['net_hourly_cents']??null]];
    }

    private function bookingMetaMap(int $bid, string $key): array
    {
        $value=$this->rows('SELECT value FROM bs_bookings_meta WHERE bid=? AND `key`=? ORDER BY bmid DESC LIMIT 1',[$bid,$key])[0]['value']??'{}';
        $map=json_decode($value,true);
        return is_array($map)?$map:[];
    }

    /**
     * Legacy bills did not store their tariff. Recover it only from a matching
     * configured rule/product and the original (not allocated) bill total.
     * Never divide the rounded charge by the billed duration.
     */
    private function billHourlyRate(array $booking, array $bill, DateTime $start, DateTime $end): ?int
    {
        $bid=(int)$booking['bid']; $bbid=$bill['bbid']??null;
        if ($bbid) {
            $rates=$this->bookingMetaMap($bid,self::HOURLY_META_KEY);
            if (array_key_exists($bbid,$rates)) return $rates[$bbid]===null?null:(int)$rates[$bbid];
            $stored=$this->rows('SELECT * FROM bs_bookings_bills WHERE bid=? AND bbid=?',[$bid,$bbid])[0]??null;
            if ($stored) $bill=$stored;
        }
        $square=$this->sm->get('Square\Manager\SquareManager')->get($booking['sid'],false);
        if (!$square) return null;
        $productMap=$this->bookingMetaMap($bid,EquipmentService::META_KEY);
        if ($bbid && isset($productMap[$bbid])) {
            $product=$this->sm->get('Square\Manager\SquareProductManager')->get($productMap[$bbid],false);
            if (!$product || !$product->isHourly() || empty($bill['time'])) return null;
            if (!empty($bill['service_start'])) $start=new DateTime($bill['service_start']);
            if (!empty($bill['service_end'])) $end=new DateTime($bill['service_end']);
            if ($product->priceOn($start)!==$product->priceOn((clone $end)->modify('-1 second'))) return null;
            $rate=$product->getNetHourlyCents($start);
            $gross=(int)round($product->priceOn($start)*$bill['time']/3600*($product->need('gross')?1:1+$product->need('rate')/100));
            return $gross===(int)$bill['price'] && (int)$product->need('rate')===(int)$bill['rate'] ? $rate : null;
        }
        // A generated room line has its service interval. Older fallback
        // room lines without it can be matched against the reservation.
        if ($bbid && (empty($bill['quantity']) || empty($bill['time']))) return null;
        if (!empty($bill['service_start']) && !empty($bill['service_end'])) {
            $start=new DateTime($bill['service_start']); $end=new DateTime($bill['service_end']);
        } elseif ($bbid && (empty($bill['quantity']) || empty($bill['time'])
            || (int)$bill['time']!==$end->getTimestamp()-$start->getTimestamp())) return null;
        if ($start >= $end) return null;
        try {
            $price=$this->sm->get('Square\Manager\SquarePricingManager')->getFinalPricingInRange(clone $start,clone $end,$square,$booking['quantity']);
            if ($price && (int)$price['price']===(int)$bill['price'] && (int)$price['rate']===(int)$bill['rate']) {
                return $price['net_hourly_cents']??null;
            }
        } catch (\Throwable $error) {
            // No unambiguous original room tariff available.
        }
        return null;
    }

    private function cancellationHourlyRate(array $row, array $line): ?int
    {
        if (array_key_exists('net_hourly_cents',$line)) return $line['net_hourly_cents']===null?null:(int)$line['net_hourly_cents'];
        $booking=$this->rows('SELECT * FROM bs_bookings WHERE bid=?',[$row['bid']])[0]??null;
        if (!$booking) return null;
        return $this->billHourlyRate($booking,$line,new DateTime($row['starts_at']),new DateTime($row['ends_at']));
    }

    /**
     * Existing bills are authoritative. Allocate booking-level cents over reservation
     * durations by cumulative rounding, including slices removed by cancellation.
     */
    private function lines(array $booking, DateTime $start, DateTime $end): array
    {
        $bills = $this->rows('SELECT bbid, description, price, rate, service_start, service_end, quantity, time, gross FROM bs_bookings_bills WHERE bid=? ORDER BY bbid', [$booking['bid']]);
        if (!$bills) return $this->pricing($booking, $start, $end);
        $ranges = [];
        foreach ($this->rows('SELECT date,time_start,time_end FROM bs_reservations WHERE bid=?', [$booking['bid']]) as $r) {
            [$a,$b] = self::interval($r);
            $ranges[] = [$a->getTimestamp(),$b->getTimestamp()];
        }
        foreach ($this->rows('SELECT starts_at,ends_at FROM bs_billing_cancellations WHERE bid=?', [$booking['bid']]) as $r) {
            // Whole-booking cancellations retain their original reservation rows.
            $ranges[] = [strtotime($r['starts_at']),strtotime($r['ends_at'])];
        }
        // Merge to avoid counting retained cancellation slices twice.
        sort($ranges);
        $merged = [];
        foreach ($ranges as [$a,$b]) {
            $last = count($merged)-1;
            if ($last >= 0 && $a <= $merged[$last][1]) $merged[$last][1] = max($b,$merged[$last][1]);
            else $merged[] = [$a,$b];
        }
        $total=0; $before=0; $length=0;
        foreach ($merged as [$a,$b]) {
            $total += max(0,$b-$a);
            $before += max(0,min($b,$start->getTimestamp())-$a);
            $length += max(0,min($b,$end->getTimestamp())-max($a,$start->getTimestamp()));
        }
        if (!$total || !$length) return [];
        $allocated = [];
        foreach ($bills as $bill) {
            $bill['net_hourly_cents']=$this->billHourlyRate($booking,$bill,$start,$end);
            $amount = (int)$bill['price'];
            if ($bill['service_start'] && $bill['service_end']) {
                $a=strtotime($bill['service_start']); $b=strtotime($bill['service_end']);
                $x=max($a,$start->getTimestamp()); $y=min($b,$end->getTimestamp());
                if ($x >= $y || $b <= $a) continue;
                $bill['price']=(int)round($amount*($y-$a)/($b-$a))-(int)round($amount*($x-$a)/($b-$a));
            } else {
                $bill['price']=(int)round($amount*($before+$length)/$total)-(int)round($amount*$before/$total);
            }
            $allocated[]=$bill;
        }
        return $allocated;
    }

    /** Read-only quote using the same price allocation and policy used at cancellation. */
    public function cancellationQuote(int $bid, ?int $rid=null, ?DateTime $start=null, ?DateTime $end=null): array
    {
        $booking=$this->rows('SELECT * FROM bs_bookings WHERE bid=?',[$bid])[0]??null;
        $quote=['rows'=>[],'maximum'=>0,'unknown'=>false,'rules'=>[]];
        if (!$booking || $booking['status']==='cancelled') return $quote;
        $square=$this->sm->get('Square\Manager\SquareManager')->get($booking['sid']);
        $now=new DateTime();
        $rules=self::cancellationRules($square);
        $quote['rules']=$rules;
        $rows=$this->rows('SELECT * FROM bs_reservations WHERE bid=?'.($rid!==null?' AND rid=?':''),$rid!==null?[$bid,$rid]:[$bid]);
        foreach ($rows as $r) {
            [$a,$b]=self::interval($r);
            $a=$start?max($a,$start):$a; $b=$end?min($b,$end):$b;
            if ($a >= $b) continue;
            $completed=$b <= $now;
            $fee=$completed?100:self::feePercent($a->getTimestamp()-$now->getTimestamp(),$rules['free'],$rules['reduced'],$rules['reduced_rate'],$rules['late_rate']);
            if ($booking['status_billing']!=='pending') $fee=0;
            $lines=$this->lines($booking,$a,$b);
            $maximum=0;
            foreach($lines as $line) $maximum+=(int)round((int)$line['price']*$fee/100);
            $unknown=$fee>0 && !$lines;
            $quote['rows'][]=['rid'=>$r['rid'],'uid'=>$booking['uid'],'sid'=>$booking['sid'],'start'=>$a->format('Y-m-d H:i:s'),'end'=>$b->format('Y-m-d H:i:s'),
                'cancelled_at'=>$now->format('Y-m-d H:i:s'),'fee_percent'=>$fee,'lines'=>$lines,'maximum'=>$maximum,'unknown'=>$unknown,'completed'=>$completed];
            $quote['maximum']+=$maximum;
            $quote['unknown']=$quote['unknown']||$unknown;
        }
        return $quote;
    }

    /** Capture the price and policy before a reservation is changed or deleted. */
    public function recordCancellation(int $bid, ?int $rid = null, ?DateTime $start = null, ?DateTime $end = null): void
    {
        foreach ($this->cancellationQuote($bid,$rid,$start,$end)['rows'] as $row) {
            $this->exec('INSERT IGNORE INTO bs_billing_cancellations (bid,rid,uid,sid,starts_at,ends_at,cancelled_at,fee_percent,original_lines) VALUES (?,?,?,?,?,?,?,?,?)',
                [$bid,$row['rid'],$row['uid'],$row['sid'],$row['start'],$row['end'],$row['cancelled_at'],$row['fee_percent'],json_encode($row['lines'],JSON_THROW_ON_ERROR)]);
        }
    }

    private function item(string $source, string $date, string $description, int $gross, int $rate, ?int $hourly=null): array
    {
        $net = (int) round($gross * 100 / (100 + $rate));
        return ['source_key'=>$source,'service_date'=>$date,'description'=>$description,'total_cents'=>$gross,
            'net_cents'=>$net,'tax_cents'=>$gross-$net,'vat_rate'=>$rate,'net_hourly_cents'=>$hourly];
    }

    public static function month(string $period): DateTime
    {
        $date = DateTime::createFromFormat('!Y-m', $period);
        if (!$date || $date->format('Y-m') !== $period) throw new RuntimeException('Ungültiger Abrechnungsmonat.');
        return $date;
    }

    /**
     * Recorded cancellations are history, including those with a zero fee.
     * Future fees are maximum estimates until the original interval ends.
     * Only finalized, nonzero amounts enter the invoice items.
     */
    public function cancellationHistory(?int $uid=null, ?string $from=null, ?string $to=null): array
    {
        $where=[]; $params=[];
        if ($uid !== null) {
            $where[]='c.uid=?'; $params[]=$uid;
            $where[]="(b.bid IS NULL OR b.visibility='public')";
        }
        if ($from !== null) { $where[]='c.starts_at>=?'; $params[]=$from; }
        if ($to !== null) { $where[]='c.starts_at<?'; $params[]=$to; }
        $sql='SELECT c.* FROM bs_billing_cancellations c LEFT JOIN bs_bookings b ON b.bid=c.bid'
            .($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY c.starts_at DESC,c.cid DESC';
        $history=[];
        foreach ($this->rows($sql,$params) as $row) {
            $a=strtotime($row['starts_at']); $b=strtotime($row['ends_at']);
            $fee=(int)$row['fee_percent'];
            $completed=strtotime($row['cancelled_at']) >= $b;
            $provisional=$fee>0 && $b>time();
            $uncovered=max(0,$b-$a);
            if ($fee && !$provisional && !$completed) {
                $replacement=[];
                foreach ($this->rows("SELECT r.date,r.time_start,r.time_end FROM bs_reservations r JOIN bs_bookings b ON b.bid=r.bid WHERE b.sid=? AND b.bid<>? AND b.uid<>? AND b.status<>'cancelled' AND COALESCE(r.booked_at,b.created)>=? AND r.date>=? AND r.date<=?",[$row['sid'],$row['bid'],$row['uid'],$row['cancelled_at'],date('Y-m-d',$a),date('Y-m-d',$b)]) as $r) {
                    [$x,$y]=self::interval($r);
                    $replacement[]=[$x->getTimestamp(),$y->getTimestamp()];
                }
                $uncovered=self::uncovered($a,$b,$replacement);
            }
            $original=json_decode($row['original_lines'],true,512,JSON_THROW_ON_ERROR);
            $unknown=$fee>0 && $uncovered>0 && !$original;
            $amount=0; $items=[];
            foreach ($original as $i=>$line) {
                $cost=(int)round((int)$line['price']*$fee/100*$uncovered/max(1,$b-$a));
                $amount+=$cost;
                if (!$provisional && $cost) $items[]=$this->item('c:'.$row['cid'].':'.$i,date('Y-m-d',$a),
                    ($completed ? 'Raumnutzung ' : 'Stornogebühr '.$fee.'% ('.round($uncovered/60).' Min.) ').$line['description'],$cost,(int)$line['rate'],$this->cancellationHourlyRate($row,$line));
            }
            $invoiced=false;
            $invoice=$this->rows('SELECT iid,issued_at FROM bs_invoices WHERE uid=? AND period=?',
                [$row['uid'],date('Y-m-01',$a)])[0]??null;
            if ($invoice) {
                $archived=$this->rows('SELECT total_cents FROM bs_invoice_items WHERE iid=? AND source_key LIKE ?',
                    [$invoice['iid'],'c:'.$row['cid'].':%']);
                if ($archived) {
                    $amount=array_sum(array_column($archived,'total_cents'));
                    $invoiced=true;
                    $unknown=false;
                }
            }
            $history[]=array_merge($row,['legacy'=>false,'provisional'=>$provisional,'unknown'=>$unknown,
                'amount_cents'=>$amount,'items'=>$items,'completed'=>$completed,'invoiced'=>$invoiced,
                'invoice_exists'=>boolval($invoice)]);
        }
        // Older cancellations may have retained reservations but no fee snapshot.
        // Never invent a historical fee from today's room settings.
        $where=["b.status='cancelled'",'NOT EXISTS (SELECT 1 FROM bs_billing_cancellations c WHERE c.bid=b.bid AND c.rid=r.rid)'];
        $params=[];
        if ($uid !== null) { $where[]='b.uid=?'; $where[]="b.visibility='public'"; $params[]=$uid; }
        if ($from !== null) { $where[]='r.date>=?'; $params[]=$from; }
        if ($to !== null) { $where[]='r.date<?'; $params[]=$to; }
        foreach ($this->rows("SELECT b.bid,b.uid,b.sid,r.rid,r.date,r.time_start,r.time_end,
            (SELECT bm.value FROM bs_bookings_meta bm WHERE bm.bid=b.bid AND bm.`key`='cancelled' ORDER BY bm.bmid DESC LIMIT 1) cancelled_at
            FROM bs_bookings b LEFT JOIN bs_reservations r ON b.bid=r.bid WHERE ".implode(' AND ',$where),$params) as $row) {
            // A partial cancellation can already have a snapshot for a deleted
            // reservation; avoid adding an extra undated legacy entry.
            if (!$row['rid'] && $this->rows('SELECT cid FROM bs_billing_cancellations WHERE bid=? LIMIT 1',[$row['bid']])) continue;
            $a=$b=null;
            if ($row['date']) [$a,$b]=self::interval($row);
            $history[]=array_merge($row,['starts_at'=>$a?$a->format('Y-m-d H:i:s'):null,
                'ends_at'=>$b?$b->format('Y-m-d H:i:s'):null,'legacy'=>true,'provisional'=>false,
                'unknown'=>true,'fee_percent'=>null,'amount_cents'=>null,'items'=>[],'completed'=>false]);
        }
        usort($history,static fn($a,$b)=>strcmp($b['starts_at']??'',$a['starts_at']??''));
        return $history;
    }

    public function preview(string $period): array
    {
        $start = self::month($period); $end = (clone $start)->modify('+1 month');
        $from=$start->format('Y-m-d'); $to=$end->format('Y-m-d');
        $result=[]; $warnings=[];
        $rows=$this->rows("SELECT r.*, b.uid,b.sid,b.status,b.status_billing,b.quantity,b.visibility,u.alias FROM bs_reservations r JOIN bs_bookings b ON b.bid=r.bid JOIN bs_users u ON u.uid=b.uid WHERE r.date>=? AND r.date<? AND b.status<>'cancelled' AND b.status_billing='pending' ORDER BY r.date,r.time_start,r.rid",[$from,$to]);
        foreach ($rows as $row) {
            [$a,$b]=self::interval($row);
            $lines=$this->lines($row,$a,$b);
            if (!$lines) { $warnings[$row['uid']][]=$row['date'].' '.$row['time_start'].' – Buchung #'.$row['bid'].' ohne eindeutige Preisposition'; $result[$row['uid']] ??= []; }
            foreach ($lines as $i=>$line) {
                $result[$row['uid']][]=$this->item('r:'.$row['rid'].':'.($line['bbid']??('fallback-'.$i)),$row['date'],
                    $a->format('H:i').'–'.$b->format('H:i').' '.$line['description'],(int)$line['price'],(int)$line['rate'],$line['net_hourly_cents']??null);
            }
        }
        $cancellations=[];
        foreach (array_reverse($this->cancellationHistory(null,$from,$to)) as $row) {
            $uid=$row['uid'];
            $cancellations[$uid][]=$row;
            $result[$uid] ??= [];
            if ($row['legacy'] || $row['provisional']) continue;
            if ($row['unknown']) $warnings[$uid][]='Storno #'.$row['cid'].' ohne ursprüngliche Preisposition';
            foreach ($row['items'] as $item) $result[$uid][]=$item;
        }
        $existing = array_column($this->rows('SELECT * FROM bs_invoices WHERE period=?',[$from]),null,'uid');
        foreach ($result as $uid=>$items) {
            $user = $this->sm->get('User\Manager\UserManager')->get($uid,false);
            $result[$uid]=['uid'=>$uid,'name'=>$user ? $user->get('alias') : '#'.$uid,'items'=>$items,
                'total_cents'=>array_sum(array_column($items,'total_cents')),'invoice'=>$existing[$uid]??null,'warnings'=>$warnings[$uid]??[],'cancellations'=>$cancellations[$uid]??[]];
        }
        // Retain issued invoices even if a booking was subsequently modified.
        foreach ($existing as $uid=>$invoice) {
            $snapshot=json_decode($invoice['snapshot'],true);
            $result[$uid]=['uid'=>$uid,'name'=>$snapshot['recipient']['name'],'items'=>$this->items($invoice['iid']),'total_cents'=>(int)$invoice['total_cents'],'invoice'=>$invoice,'warnings'=>[],'cancellations'=>$cancellations[$uid]??[]];
        }
        return $result;
    }

    public function invoiceSettings(): array
    {
        return $this->rows('SELECT * FROM bs_invoice_settings WHERE id=1')[0] ?? [
            'prefix'=>'TH-', 'year_digits'=>2, 'sequence_digits'=>3, 'logo'=>null,
            'auto_send'=>0, 'copy_email'=>'', 'copy_mode'=>'bcc',
        ];
    }

    public function saveInvoiceSettings(array $input, ?string $logo = null): void
    {
        $prefix=strtoupper(trim((string)($input['prefix']??'')));
        $year=(int)($input['year_digits']??0);
        $digits=(int)($input['sequence_digits']??0);
        $email=trim((string)($input['copy_email']??''));
        $mode=(string)($input['copy_mode']??'bcc');
        if (!preg_match('/^[A-Z0-9_-]{0,32}$/D',$prefix) || !in_array($year,[2,4],true) || $digits<3 || $digits>8) {
            throw new RuntimeException('Ungültiger Rechnungskreis. Präfix: A–Z, Zahlen, - oder _; Jahr: 2 oder 4 Stellen; Nummer: 3–8 Stellen.');
        }
        if (($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) || !in_array($mode,['cc','bcc'],true)) {
            throw new RuntimeException('Ungültige CC/BCC-Adresse oder Kopie-Einstellung.');
        }
        if ($logo!==null && $logo!=='') InvoiceLogo::decode($logo);
        $auto=!empty($input['auto_send'])?1:0;
        // A null logo means retain the current image; an empty logo means remove.
        $this->exec('INSERT INTO bs_invoice_settings (id,prefix,year_digits,sequence_digits,logo,auto_send,copy_email,copy_mode) VALUES (1,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE prefix=VALUES(prefix),year_digits=VALUES(year_digits),sequence_digits=VALUES(sequence_digits),logo=IF(?=1,VALUES(logo),logo),auto_send=VALUES(auto_send),copy_email=VALUES(copy_email),copy_mode=VALUES(copy_mode)',
            [$prefix,$year,$digits,$logo===''?null:$logo,$auto,$email,$mode,$logo!==null?1:0]);
    }

    public static function formatNumber(string $prefix,int $year,int $sequence,int $yearDigits=2,int $sequenceDigits=3): string
    {
        return $prefix.substr((string)$year,-$yearDigits).str_pad((string)$sequence,$sequenceDigits,'0',STR_PAD_LEFT);
    }

    private function nextInvoiceNumber(array $settings, int $year): string
    {
        // The counter row is locked by the upsert until the invoice commits.
        $prefix=$settings['prefix'];
        $this->exec('INSERT INTO bs_invoice_sequences (prefix,invoice_year,last_number) VALUES (?,?,1) ON DUPLICATE KEY UPDATE last_number=last_number+1',[$prefix,$year]);
        $sequence=(int)$this->rows('SELECT last_number FROM bs_invoice_sequences WHERE prefix=? AND invoice_year=?',[$prefix,$year])[0]['last_number'];
        return self::formatNumber($prefix,$year,$sequence,(int)$settings['year_digits'],(int)$settings['sequence_digits']);
    }

    public function issueBatch(string $period, bool $automatic=false): array
    {
        if ((clone self::month($period))->modify('+1 month') > new DateTime()) throw new RuntimeException('Nur abgeschlossene Monate können abgerechnet werden.');
        if ($automatic && $period!==date('Y-m',strtotime('first day of last month'))) {
            throw new RuntimeException('Der automatische Rechnungslauf darf nur den Vormonat abrechnen.');
        }
        $result=['created'=>0,'existing'=>0,'sent'=>0,'errors'=>[]];
        $options=$this->sm->get('Base\Manager\OptionManager');
        if ($automatic && $options->get(MonthlyBillingRunner::manualClosedOption($period),'0')==='1') return $result;
        $settings=$this->invoiceSettings();
        foreach ($this->preview($period) as $uid=>$group) {
            if (!$group['invoice'] && !$group['items'] && !$group['warnings']) continue;
            try {
                // Existing manual invoices are not part of the automatic run,
                // even when automatic mail delivery is switched on later.
                if ($automatic && $group['invoice']) {
                    $result['existing']++;
                    $snapshot=json_decode($group['invoice']['snapshot'],true);
                    if (empty($snapshot['automatic_issue'])) continue;
                    $id=(int)$group['invoice']['iid'];
                } else {
                    $created=false;
                    $id=$this->issue($period,(int)$uid,$automatic,$created);
                    $result[$created?'created':'existing']++;
                    if ($automatic && !$created) {
                        // A manual issue may have won a concurrent race.
                        $snapshot=json_decode($this->invoice($id)['snapshot'],true);
                        if (empty($snapshot['automatic_issue'])) continue;
                    }
                }
                if ($settings['auto_send'] && $this->sendInvoice($id)) $result['sent']++;
            } catch (\Throwable $e) {
                $result['errors'][]=$group['name'].': '.$e->getMessage();
            }
        }
        if (!$automatic && !$result['errors']) {
            $options->set(MonthlyBillingRunner::manualClosedOption($period),'1');
        }
        return $result;
    }

    /** Return false for invoices already sent. Delivery failures leave the invoice retryable. */
    public function sendInvoice(int $iid): bool
    {
        $this->db->beginTransaction();
        try {
            $this->rows('SELECT iid FROM bs_invoices WHERE iid=? FOR UPDATE',[$iid]);
            $invoice=$this->invoice($iid);
            if ($invoice['sent_at']) { $this->db->commit(); return false; }
            $invoice=$this->invoiceForRendering($invoice);
            $snapshot=json_decode($invoice['snapshot'],true,512,JSON_THROW_ON_ERROR);
            $number=self::number($invoice);
            $settings=$this->invoiceSettings();
            if (!filter_var($snapshot['recipient']['email'],FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Keine gültige Empfänger-E-Mail hinterlegt.');
            $from=$this->sm->get('Base\Manager\ConfigManager')->need('mail.address');
            $copies=$settings['copy_email']?[$settings['copy_mode']=>$settings['copy_email']]:[];
            $this->sm->get('Base\Service\MailService')->sendPlain($from,$snapshot['issuer']['name'],$snapshot['issuer']['email'],null,$snapshot['recipient']['email'],$snapshot['recipient']['name'],'Rechnung '.$number,self::invoiceEmailBody($snapshot),[
                ['name'=>$number.'.pdf','type'=>'application/pdf','content'=>InvoicePdf::render($invoice,$this->items($iid))]
            ],$copies);
            $this->markSent($iid);
            $this->db->commit();
            return true;
        } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    public static function recipientName(\User\Entity\User $user): string
    {
        // Company and family profiles store their billing name in "name".
        if (in_array($user->getMeta('gender'), ['firm','family'], true)) {
            $name=trim((string)$user->getMeta('name',''));
        } else {
            $name=trim(trim((string)$user->getMeta('firstname','')).' '.trim((string)$user->getMeta('lastname','')));
        }
        return $name !== '' ? $name : trim((string)$user->get('alias'));
    }

    private static function normalizedGender($gender): string
    {
        return match (strtolower(trim((string)$gender))) {
            'female', 'frau', 'mrs', 'mrs.', 'ms', 'ms.' => 'female',
            'male', 'herr', 'mr', 'mr.' => 'male',
            'family', 'familie' => 'family',
            'firm', 'firma' => 'firm',
            default => '',
        };
    }

    /**
     * Old invoices predate the stored salutation fields. Add missing fields
     * for display only, preserving the issued recipient name and all amounts.
     */
    public static function completeRecipientSalutation(array $recipient, ?\User\Entity\User $user): array
    {
        if (!$user) return $recipient;
        if (self::normalizedGender($recipient['gender']??'') === '') {
            $recipient['gender']=$user->getMeta('gender','');
        }
        // Do not substitute a different surname after a profile name change.
        if (trim((string)($recipient['lastname']??'')) === ''
            && in_array(trim((string)($recipient['name']??'')), [self::recipientName($user),trim((string)$user->get('alias'))], true)) {
            $recipient['lastname']=trim((string)$user->getMeta('lastname',''));
        }
        return $recipient;
    }

    public function invoiceForRendering(array $invoice): array
    {
        $snapshot=json_decode($invoice['snapshot'],true,512,JSON_THROW_ON_ERROR);
        $recipient=$snapshot['recipient'];
        if (self::normalizedGender($recipient['gender']??'') === '' || trim((string)($recipient['lastname']??'')) === '') {
            $user=$this->sm->get('User\Manager\UserManager')->get($invoice['uid'],false);
            $snapshot['recipient']=self::completeRecipientSalutation($recipient,$user);
            $invoice['snapshot']=json_encode($snapshot,JSON_THROW_ON_ERROR);
        }
        return $invoice;
    }

    /** Use the billing recipient snapshot for consistent PDF and email salutations. */
    public static function recipientSalutation(array $recipient): string
    {
        $name=trim((string)($recipient['lastname']??''));
        if ($name === '') $name=trim((string)($recipient['name']??''));
        if ($name !== '') {
            if (self::normalizedGender($recipient['gender']??'') === 'female') return 'Sehr geehrte Frau '.$name.',';
            if (self::normalizedGender($recipient['gender']??'') === 'male') return 'Sehr geehrter Herr '.$name.',';
        }
        return 'Sehr geehrte Damen und Herren,';
    }

    public static function invoiceEmailBody(array $snapshot): string
    {
        return self::recipientSalutation($snapshot['recipient'])
            ."\n\nAnbei finden Sie die Rechnung für den vergangenen Zeitraum."
            ."\n\nMit freundlichen Grüßen\n".$snapshot['issuer']['name'];
    }

    private function invoiceSnapshot(int $uid,array $settings): array
    {
        $user=$this->sm->get('User\Manager\UserManager')->get($uid);
        $options=$this->sm->get('Base\Manager\OptionManager');
            $snapshot=['recipient'=>['name'=>self::recipientName($user),'gender'=>$user->getMeta('gender',''),'lastname'=>trim((string)$user->getMeta('lastname','')),'email'=>$user->get('email'),'address'=>trim($user->getMeta('street','')."\n".$user->getMeta('zip','').' '.$user->getMeta('city',''))],
                'issuer'=>['name'=>$options->get('client.name.full',''),'address'=>$options->get('billing.issuer.address',''),'vat_id'=>$options->get('billing.issuer.vat-id',''),'email'=>$options->get('client.contact.email',''),'payment'=>$options->get('billing.issuer.payment',''),'tax_note'=>$options->get('billing.issuer.tax-note','')]];
        // Store the letterhead with the invoice so later configuration changes
        // do not change previously issued invoices.
        $snapshot['issuer']['website']=$options->get('client.website','');
        $snapshot['issuer']['phone']=$options->get('client.contact.phone','');
        foreach (['place'=>'place','signature'=>'signature','intro'=>'intro','bank-details'=>'bank_details'] as $option=>$key) {
            $snapshot['issuer'][$key]=$options->get('billing.issuer.'.$option,'');
        }
        $snapshot['logo']=$settings['logo']?base64_encode($settings['logo']):null;
        return $snapshot;
    }

    /** Draft PDF data: never allocates a number, creates an invoice or sends mail. */
    public function invoicePreview(string $period,int $uid): array
    {
        $date=self::month($period);
        $group=$this->preview($period)[$uid]??null;
        if (!$group || !$group['items']) throw new RuntimeException('Keine abrechenbaren Positionen für die Vorschau.');
        $settings=$this->invoiceSettings();
        $net=array_sum(array_column($group['items'],'net_cents'));
        $tax=array_sum(array_column($group['items'],'tax_cents'));
        return ['invoice'=>[
            'invoice_number'=>'VORSCHAU', 'preview'=>true,'period'=>$date->format('Y-m-d'),'issued_at'=>date('Y-m-d H:i:s'),
            'currency'=>$this->sm->get('Base\Manager\ConfigManager')->get('i18n.currency','EUR'),
            'net_cents'=>$net,'tax_cents'=>$tax,'total_cents'=>$net+$tax,
            'snapshot'=>json_encode($this->invoiceSnapshot($uid,$settings),JSON_THROW_ON_ERROR),
            'warnings'=>$group['warnings'],
        ],'items'=>$group['items']];
    }

    public function issue(string $period, int $uid, bool $automatic=false, ?bool &$created=null): int
    {
        $created=false;
        $date=self::month($period);
        if ($automatic && $period!==date('Y-m',strtotime('first day of last month'))) throw new RuntimeException('Der automatische Rechnungslauf darf nur den Vormonat abrechnen.');
        if ((clone $date)->modify('+1 month') > new DateTime()) throw new RuntimeException('Nur abgeschlossene Monate können abgerechnet werden.');
        $this->db->beginTransaction();
        try {
            $this->rows('SELECT uid FROM bs_users WHERE uid=? FOR UPDATE',[$uid]);
            $existing=$this->rows('SELECT iid FROM bs_invoices WHERE period=? AND uid=? FOR UPDATE',[$date->format('Y-m-d'),$uid]);
            if ($existing) { $this->db->commit(); return (int)$existing[0]['iid']; }
            $group=$this->preview($period)[$uid]??null;
            if (!$group || !$group['items']) throw new RuntimeException('Keine abrechenbaren Positionen.');
            if ($group['warnings']) throw new RuntimeException('Bitte zuerst fehlende Preispositionen klären.');
            $settings=$this->invoiceSettings();
            $snapshot=$this->invoiceSnapshot($uid,$settings);
            $snapshot['automatic_issue']=$automatic;
            $snapshot['item_hourly_rates']=array_column($group['items'],'net_hourly_cents','source_key');
            if (!$snapshot['issuer']['name'] || !$snapshot['issuer']['address'] || !$snapshot['recipient']['name'] || !$snapshot['recipient']['address']) throw new RuntimeException('Bitte vollständige Rechnungssteller- und Empfängeradresse hinterlegen.');
            $issuedAt=new DateTime();
            $number=$this->nextInvoiceNumber($settings,(int)$issuedAt->format('Y'));
            $currency=$this->sm->get('Base\Manager\ConfigManager')->get('i18n.currency','EUR');
            $net=array_sum(array_column($group['items'],'net_cents')); $tax=array_sum(array_column($group['items'],'tax_cents'));
            $this->exec('INSERT INTO bs_invoices (invoice_number,uid,period,issued_at,currency,net_cents,tax_cents,total_cents,snapshot) VALUES (?,?,?,?,?,?,?,?,?)',
                [$number,$uid,$date->format('Y-m-d'),$issuedAt->format('Y-m-d H:i:s'),$currency,$net,$tax,$net+$tax,json_encode($snapshot,JSON_THROW_ON_ERROR)]);
            $id=(int)$this->db->lastInsertId();
            foreach ($group['items'] as $item) $this->exec('INSERT INTO bs_invoice_items (iid,description,service_date,net_cents,tax_cents,total_cents,vat_rate,source_key) VALUES (?,?,?,?,?,?,?,?)',
                [$id,$item['description'],$item['service_date'],$item['net_cents'],$item['tax_cents'],$item['total_cents'],$item['vat_rate'],$item['source_key']]);
            $this->db->commit();
            $created=true;
            return $id;
        } catch (\Throwable $e) { if($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    public function legacyCancellations(string $period): int
    {
        $start=self::month($period); $end=(clone $start)->modify('+1 month');
        return (int)$this->rows("SELECT COUNT(*) AS n FROM bs_reservations r JOIN bs_bookings b ON b.bid=r.bid WHERE r.date>=? AND r.date<? AND b.status='cancelled' AND NOT EXISTS (SELECT 1 FROM bs_billing_cancellations c WHERE c.bid=b.bid AND c.rid=r.rid)",[$start->format('Y-m-d'),$end->format('Y-m-d')])[0]['n'];
    }

    public function items(int $iid): array
    {
        $items=$this->rows('SELECT * FROM bs_invoice_items WHERE iid=? ORDER BY service_date,id',[$iid]);
        $snapshot=json_decode($this->rows('SELECT snapshot FROM bs_invoices WHERE iid=?',[$iid])[0]['snapshot']??'{}',true);
        $rates=$snapshot['item_hourly_rates']??[];
        if (!is_array($rates)) $rates=[];
        foreach ($items as &$item) {
            $source=$item['source_key'];
            if (array_key_exists($source,$rates)) { $item['net_hourly_cents']=$rates[$source]; continue; }
            $item['net_hourly_cents']=null;
            if (preg_match('/^c:(\d+):(\d+)$/D',$source,$m)) {
                $row=$this->rows('SELECT * FROM bs_billing_cancellations WHERE cid=?',[$m[1]])[0]??null;
                if (!$row) continue;
                $lines=json_decode($row['original_lines'],true);
                if (isset($lines[$m[2]])) $item['net_hourly_cents']=$this->cancellationHourlyRate($row,$lines[$m[2]]);
            } elseif (preg_match('/^r:(\d+):(.+)$/D',$source,$m)) {
                $row=$this->rows('SELECT r.*, b.sid,b.quantity FROM bs_reservations r JOIN bs_bookings b ON b.bid=r.bid WHERE r.rid=?',[$m[1]])[0]??null;
                if (!$row) continue;
                [$a,$b]=self::interval($row);
                foreach ($this->lines($row,$a,$b) as $i=>$line) {
                    if ((string)($line['bbid']??('fallback-'.$i))===$m[2] && (int)$line['price']===(int)$item['total_cents']) {
                        $item['net_hourly_cents']=$line['net_hourly_cents']??null;
                        break;
                    }
                }
            }
        }
        unset($item);
        return $items;
    }
    public function paymentOverview(): array
    {
        $invoices=$this->rows("SELECT i.iid,i.period,i.invoice_number,i.issued_at,i.total_cents,
            JSON_UNQUOTE(JSON_EXTRACT(i.snapshot,'$.recipient.name')) recipient_name,
            COALESCE((SELECT SUM(amount_cents) FROM bs_invoice_payments p WHERE p.iid=i.iid),0) paid_cents
            FROM bs_invoices i");
        // Sort the displayed number, including legacy numbers and longer sequences.
        usort($invoices,static fn($a,$b)=>strnatcasecmp(self::number($a),self::number($b)) ?: ((int)$a['iid'] <=> (int)$b['iid']));
        return $invoices;
    }
    public function invoices(int $uid): array { return $this->rows('SELECT i.*, COALESCE((SELECT SUM(amount_cents) FROM bs_invoice_payments p WHERE p.iid=i.iid),0) paid_cents FROM bs_invoices i WHERE uid=? ORDER BY period DESC',[$uid]); }
    public function invoice(int $iid): array
    {
        $row=$this->rows('SELECT i.*, COALESCE((SELECT SUM(amount_cents) FROM bs_invoice_payments p WHERE p.iid=i.iid),0) paid_cents FROM bs_invoices i WHERE iid=?',[$iid])[0]??null;
        if (!$row) throw new RuntimeException('Rechnung nicht gefunden.');
        return $row;
    }
    public function payment(int $iid,int $amount,string $reference,?string $paidDate=null): void
    {
        if ($amount<=0) throw new RuntimeException('Ungültiger Zahlungsbetrag.');
        $paidAt=date('Y-m-d H:i:s');
        if ($paidDate!==null) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$paidDate)
                || !($date=DateTime::createFromFormat('!Y-m-d',$paidDate))
                || $date->format('Y-m-d')!==$paidDate || $paidDate>date('Y-m-d')) {
                throw new RuntimeException('Bitte ein gültiges Überweisungsdatum eingeben (nicht in der Zukunft).');
            }
            $paidAt=$date->format('Y-m-d H:i:s');
        }
        $this->db->beginTransaction();
        try {
            $this->rows('SELECT iid FROM bs_invoices WHERE iid=? FOR UPDATE',[$iid]);
            $invoice=$this->invoice($iid);
            if ($amount > (int)$invoice['total_cents']-(int)$invoice['paid_cents']) throw new RuntimeException('Zahlung übersteigt offenen Betrag.');
            $this->exec('INSERT INTO bs_invoice_payments (iid,paid_at,amount_cents,reference) VALUES (?,?,?,?)',[$iid,$paidAt,$amount,mb_substr($reference,0,255)]);
            $this->db->commit();
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }
    public function markSent(int $iid): void { $this->exec('UPDATE bs_invoices SET sent_at=? WHERE iid=?',[date('Y-m-d H:i:s'),$iid]); }
    public static function number(array $invoice): string { return $invoice['invoice_number'] ?? ('R-'.substr($invoice['issued_at'],0,4).'-'.str_pad((string)$invoice['iid'],6,'0',STR_PAD_LEFT)); }
    public static function money(int $cents): string { return number_format($cents/100,2,',','.'); }
}
