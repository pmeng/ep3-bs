<?php
// Test transport configuration without making an SMTP connection.
chdir(dirname(__DIR__,3));
require 'vendor/autoload.php';
require 'config/init.php';
Zend\Mvc\Application::init(require 'config/application.php');

foreach ([
    ['smtp-ssl','auto',465,'ssl'],
    ['smtp-tls','auto',587,'tls'],
    ['smtp-ssl','8465',8465,'ssl'],
    ['smtp','25',25,null],
] as [$type,$configuredPort,$expectedPort,$expectedSecurity]) {
    $config=new Base\Manager\ConfigManager(['mail'=>[
        'type'=>$type,'host'=>'example.invalid','auth'=>'plain',
        'user'=>'test@example.invalid','pw'=>'dummy','port'=>$configuredPort,
    ]]);
    $transport=(new Base\Service\MailTransportService($config))->getTransport();
    $options=$transport->getOptions();
    if ((int)$options->getPort()!==$expectedPort
        || ($options->getConnectionConfig()['ssl']??null)!==$expectedSecurity) {
        throw new RuntimeException('Wrong SMTP transport options: '.$type);
    }
}
echo "SMTP transport configuration tests passed\n";
