<?php
/**
 * CLI monthly invoice job. Without --issue it only previews the closed month.
 * The administrator's automatic delivery setting controls email dispatch.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
chdir(dirname(__DIR__));
require 'config/init.php';
require 'vendor/autoload.php';

use Booking\Service\BillingService;

try {
    $args=getopt('', ['month:','issue','help']);
    if (isset($args['help'])) {
        echo "Usage: php bin/billing-monthly.php [--month=YYYY-MM] [--issue]\n";
        exit(0);
    }
    $period=$args['month']??date('Y-m',strtotime('first day of last month'));
    $app=Zend\Mvc\Application::init(require 'config/application.php');
    BillingService::month($period);
    $billing=new BillingService($app->getServiceManager());
    if (!isset($args['issue'])) {
        $groups=$billing->preview($period);
        echo sprintf("Vorschau %s: %d Empfänger, %s Gesamtbetrag. Keine Rechnungen erstellt oder E-Mails versendet.\n",$period,count($groups),BillingService::money(array_sum(array_column($groups,'total_cents'))));
        exit(0);
    }
    $result=$billing->issueBatch($period);
    printf("%s: %d erstellt, %d bereits vorhanden, %d versendet.\n",$period,$result['created'],$result['existing'],$result['sent']);
    foreach ($result['errors'] as $error) fwrite(STDERR,$error.PHP_EOL);
    exit($result['errors']?1:0);
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
