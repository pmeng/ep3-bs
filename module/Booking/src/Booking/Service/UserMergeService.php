<?php
namespace Booking\Service;

use Booking\Entity\Booking\Bill;
use RuntimeException;

class UserMergeService
{
    private $sm;
    private $db;
    private $connection;
    public function __construct($sm) {
        $this->sm=$sm;
        $connection=$sm->get('Zend\Db\Adapter\Adapter')->getDriver()->getConnection();
        $connection->connect(); $this->connection=$connection; $this->db=$connection->getResource();
    }
    private function rows($sql,$params=[]): array {
        $stmt=$this->db->prepare($sql); $stmt->execute($params); return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
    private function exec($sql,$params=[]): void {
        $stmt=$this->db->prepare($sql); $stmt->execute($params);
    }

    public function merge(int $source,int $target,int $productId=0,string $equipmentOwner='source'): array
    {
        if (!$source || !$target || $source===$target) throw new RuntimeException('Zwei unterschiedliche Benutzer auswählen.');
        $this->connection->beginTransaction();
        try {
            $users=array_column($this->rows('SELECT uid,status FROM bs_users WHERE uid IN (?,?) ORDER BY uid FOR UPDATE',[$source,$target]),null,'uid');
            foreach ([$source,$target] as $uid) {
                if (!isset($users[$uid]) || !in_array($users[$uid]['status'],['enabled','disabled','blocked','placeholder'],true)) {
                    throw new RuntimeException('Nur normale Benutzerkonten können zusammengeführt werden.');
                }
            }
            // One invoice per user/month is enforced. Do not silently lose
            // unbilled positions or modify immutable historical invoices.
            foreach ([[$source,$target],[$target,$source]] as [$a,$b]) {
                $conflicts=$this->rows("SELECT i.iid FROM bs_invoices i WHERE i.uid=? AND (
                    EXISTS(SELECT 1 FROM bs_invoices j WHERE j.uid=? AND j.period=i.period)
                    OR EXISTS(SELECT 1 FROM bs_bookings b JOIN bs_reservations r ON r.bid=b.bid WHERE b.uid=? AND r.date>=i.period AND r.date<DATE_ADD(i.period,INTERVAL 1 MONTH))
                    OR EXISTS(SELECT 1 FROM bs_billing_cancellations c WHERE c.uid=? AND c.starts_at>=i.period AND c.starts_at<DATE_ADD(i.period,INTERVAL 1 MONTH)))",[$a,$b,$b,$b]);
                if ($conflicts) throw new RuntimeException('Zusammenführung nicht möglich: Ein bereits fakturierter Monat überschneidet sich mit Buchungen oder Rechnungen des anderen Kontos. Bitte zuerst buchhalterisch klären.');
            }
            $bookings=$this->rows('SELECT * FROM bs_bookings WHERE uid=? FOR UPDATE',[$source]);
            $added=0;$skipped=0;
            if ($productId) {
                if (!in_array($equipmentOwner,['source','target'],true)) throw new RuntimeException('Ungültige Auswahl.');
                $equipmentUid=$equipmentOwner==='target'?$target:$source;
                $equipmentBookings=$equipmentOwner==='target'?$this->rows('SELECT * FROM bs_bookings WHERE uid=? FOR UPDATE',[$target]):$bookings;
                $product=$this->sm->get('Square\Manager\SquareProductManager')->get($productId,false);
                if (!$product || !$product->isHourly()) throw new RuntimeException('Bitte eine stundenbasierte Zusatzausstattung wählen.');
                foreach ($equipmentBookings as $row) {
                    if ($row['status']==='cancelled' || $row['status_billing']!=='pending') { $skipped++; continue; }
                    $reservations=$this->rows('SELECT * FROM bs_reservations WHERE bid=? ORDER BY date,time_start',[$row['bid']]);
                    if (!$reservations) { $skipped++; continue; }
                    $issued=false;
                    foreach ($reservations as $r) {
                        if ($this->rows('SELECT iid FROM bs_invoices WHERE uid=? AND period=?',[$equipmentUid,substr($r['date'],0,7).'-01'])) { $issued=true; break; }
                    }
                    if ($issued) { $skipped++; continue; }
                    $added+=$this->addEquipment($row,$reservations,$product);
                }
            }
            $this->exec('UPDATE bs_bookings SET uid=? WHERE uid=?',[$target,$source]);
            $this->exec('UPDATE bs_billing_cancellations SET uid=? WHERE uid=?',[$target,$source]);
            $this->exec('UPDATE bs_invoices SET uid=? WHERE uid=?',[$target,$source]);
            $this->exec("UPDATE bs_users SET status='deleted',email=NULL,pw=NULL WHERE uid=?",[$source]);
            $this->exec('INSERT INTO bs_users_meta(uid,`key`,value) VALUES(?,?,?)',[$source,'merged-into',(string)$target]);
            $this->connection->commit();
            return ['bookings'=>count($bookings),'equipment'=>$added,'skipped'=>$skipped];
        } catch (\Throwable $e) { if($this->connection->inTransaction())$this->connection->rollback(); throw $e; }
    }

    private function addEquipment(array $row,array $reservations,$product): int
    {
        $bookingManager=$this->sm->get('Booking\Manager\BookingManager');
        $billManager=$this->sm->get('Booking\Manager\Booking\BillManager');
        $booking=$bookingManager->get($row['bid']);
        $square=$this->sm->get('Square\Manager\SquareManager')->get($row['sid']);
        if ($product->get('sid') && $product->get('sid')!=$row['sid']) throw new RuntimeException('Die Ausstattung ist nicht in allen betreffenden Räumen verfügbar.');
        $product->setExtra('amount',1);
        $bills=$billManager->getBy(['bid'=>$row['bid']]);
        $map=EquipmentService::billMap($booking);
        $rates=json_decode($booking->getMeta(BillingService::HOURLY_META_KEY,'{}'),true)?:[];
        $createRoom=!$bills; $added=0;
        foreach ($reservations as $r) {
            [$a,$b]=BillingService::interval($r);
            if (!$product->isAvailableOn($a)) throw new RuntimeException('Die Ausstattung ist nicht an allen betroffenen Terminen verfügbar.');
            $from=$a->format('Y-m-d H:i:s');$to=$b->format('Y-m-d H:i:s');
            if ($createRoom) {
                $price=$this->sm->get('Square\Manager\SquarePricingManager')->getFinalPricingInRange(clone $a,clone $b,$square,$row['quantity']);
                if (!$price) throw new RuntimeException('Raumpreis nicht ermittelbar. Zusammenführung ohne Ausstattung möglich.');
                $bill=$billManager->save(new Bill(['bid'=>$row['bid'],'description'=>$square->get('name'),'quantity'=>$row['quantity'],'time'=>$price['seconds'],'price'=>$price['price'],'rate'=>$price['rate'],'gross'=>1,'service_start'=>$from,'service_end'=>$to]));
                $rates[$bill->need('bbid')]=$price['net_hourly_cents']??null;
            }
            $exists=false;
            foreach ($bills as $bill) {
                if ((int)($map[$bill->need('bbid')]??0)===(int)$product->need('spid') || (!isset($map[$bill->need('bbid')]) && $bill->get('description')===$product->get('name'))) {
                    if (!$bill->get('service_start') || ($bill->get('service_start')===$from && $bill->get('service_end')===$to)) { $exists=true;break; }
                }
            }
            if ($exists) continue;
            $bill=$billManager->save(new Bill($product->getBillData($a,$b,$square)+['bid'=>$row['bid'],'service_start'=>$from,'service_end'=>$to]));
            $map[$bill->need('bbid')]=(int)$product->need('spid');
            $rates[$bill->need('bbid')]=$product->getNetHourlyCents($a);
            $bills[$bill->need('bbid')]=$bill; $added++;
        }
        if ($added || $createRoom) {
            $booking->setMeta(EquipmentService::META_KEY,json_encode($map,JSON_THROW_ON_ERROR));
            $booking->setMeta(BillingService::HOURLY_META_KEY,json_encode($rates,JSON_THROW_ON_ERROR));
            $bookingManager->save($booking);
        }
        return $added;
    }
}
