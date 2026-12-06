<?php

namespace Booking\Service;

use DateTimeImmutable;
use DateTimeInterface;
use PDO;
use RuntimeException;
use Throwable;
use Zend\ServiceManager\ServiceLocatorInterface;

/** Request-triggered monthly billing; no separate process or cron is needed. */
class MonthlyBillingRunner
{
    const DAY_OPTION = 'billing.auto-issue-day';
    const STATE_OPTION = 'billing.auto-issue-state';
    const RETRY_SECONDS = 3600;

    private $sm;

    public function __construct(ServiceLocatorInterface $sm)
    {
        $this->sm = $sm;
    }

    public static function validateDay($value): int
    {
        if (!is_scalar($value) || !preg_match('/^\d{1,2}$/D',(string)$value) || (int)$value>31) {
            throw new RuntimeException('Bitte einen Monatstag von 1 bis 31 eingeben (0 = deaktiviert).');
        }
        return (int)$value;
    }

    /** The due period is always the previous calendar month. */
    public static function duePeriod(int $day, DateTimeInterface $now): ?string
    {
        if ($day<1 || $day>31 || (int)$now->format('j')<min($day,(int)$now->format('t'))) return null;
        return (DateTimeImmutable::createFromInterface($now))->modify('first day of last month')->format('Y-m');
    }

    public static function shouldRun(string $period, array $state, int $now): bool
    {
        if (($state['period']??null)!==$period) return true;
        if (!empty($state['completed'])) return false;
        return $now-(int)($state['attempted_at']??0)>=self::RETRY_SECONDS;
    }

    public static function manualClosedOption(string $period): string
    {
        return 'billing.manual-closed.'.$period;
    }

    public static function decodeState($value): array
    {
        $state=json_decode((string)$value,true);
        return is_array($state)?$state:[];
    }

    private static function scalar(PDO $db, string $query, array $params=[])
    {
        $stmt=$db->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    private static function freshOption(PDO $db, string $key)
    {
        return self::scalar($db,'SELECT value FROM bs_options WHERE `key`=? AND locale IS NULL ORDER BY oid DESC LIMIT 1',[$key]);
    }

    /**
     * Fast path for ordinary requests; acquire a database-wide nonblocking
     * lock only when due. Recheck configuration/state under the lock because
     * the option manager's per-request cache may be stale.
     */
    public function runIfDue(?callable $beforeWork=null): void
    {
        $options=$this->sm->get('Base\Manager\OptionManager');
        $now=new DateTimeImmutable();
        $period=self::duePeriod((int)$options->get(self::DAY_OPTION,'0'),$now);
        if (!$period || !self::shouldRun($period,self::decodeState($options->get(self::STATE_OPTION,'')),$now->getTimestamp())) return;

        $connection=$this->sm->get('Zend\Db\Adapter\Adapter')->getDriver()->getConnection();
        $connection->connect();
        $db=$connection->getResource();
        $lock='ep3-billing-'.substr(hash('sha256',(string)self::scalar($db,'SELECT DATABASE()')),0,40);
        if ((int)self::scalar($db,'SELECT GET_LOCK(?,0)',[$lock])!==1) return;

        try {
            $now=new DateTimeImmutable();
            $period=self::duePeriod((int)self::freshOption($db,self::DAY_OPTION),$now);
            $state=self::decodeState(self::freshOption($db,self::STATE_OPTION));
            if (!$period || !self::shouldRun($period,$state,$now->getTimestamp())) return;

            if (self::freshOption($db,self::manualClosedOption($period))==='1') {
                $options->set(self::STATE_OPTION,json_encode(['period'=>$period,'attempted_at'=>$now->getTimestamp(),
                    'finished_at'=>$now->getTimestamp(),'completed'=>true,'running'=>false,'skipped_manual'=>true,
                    'created'=>0,'existing'=>0,'sent'=>0,'error_count'=>0,'errors'=>[]],JSON_THROW_ON_ERROR));
                return;
            }

            // Persist the attempt before work. If PHP is stopped mid-run,
            // the lock is released with the connection and a later hit retries.
            $state=['period'=>$period,'attempted_at'=>$now->getTimestamp(),'completed'=>false,'running'=>true,
                'created'=>0,'existing'=>0,'sent'=>0,'error_count'=>0,'errors'=>[]];
            $options->set(self::STATE_OPTION,json_encode($state,JSON_THROW_ON_ERROR));
            if ($beforeWork) $beforeWork();

            try {
                $result=(new BillingService($this->sm))->issueBatch($period,true);
                foreach (['created','existing','sent'] as $key) $state[$key]=(int)$result[$key];
                $errors=$result['errors'];
            } catch (Throwable $error) {
                $errors=[$error->getMessage()];
            }

            $state['running']=false;
            $state['finished_at']=time();
            $state['error_count']=count($errors);
            // Keep the status small enough for the existing option column.
            $state['errors']=array_map(static fn($error)=>mb_substr((string)$error,0,300),array_slice($errors,0,20));
            $state['completed']=!$errors;
            $options->set(self::STATE_OPTION,json_encode($state,JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR));
        } finally {
            self::scalar($db,'SELECT RELEASE_LOCK(?)',[$lock]);
        }
    }
}
