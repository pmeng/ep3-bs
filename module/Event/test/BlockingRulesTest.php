<?php
require __DIR__.'/../../Base/src/Base/Entity/AbstractEntity.php';
require __DIR__.'/../../Base/src/Base/Entity/AbstractLocaleEntity.php';
require __DIR__.'/../src/Event/Entity/Event.php';
require __DIR__.'/../src/Event/Manager/BlockingRules.php';
use Event\Manager\BlockingRules;
$rule=BlockingRules::normalize(['sid'=>'1','from'=>'2027-01-01','to'=>'','start'=>'08:00','end'=>'12:00','days'=>['1','2','3','4'],'exceptions'=>'2027-01-07'],[1=>true]);
$events=BlockingRules::occurrences([1=>$rule],new DateTime('2027-01-04'),new DateTime('2027-01-09'));
if(count($events)!==3) throw new RuntimeException('Expected Mon–Wed only');
$rule['exceptions'][]='2027-01-05';
if(count(BlockingRules::occurrences([1=>$rule],new DateTime('2027-01-04'),new DateTime('2027-01-09')))!==2) throw new RuntimeException('Additional exception not applied');
$one=BlockingRules::normalize(['sid'=>'0','from'=>'2027-01-09','to'=>'','start'=>'20:00','end'=>'24:00'],[1=>true]);
$events=BlockingRules::occurrences([2=>$one],new DateTime('2027-01-08'),new DateTime('2027-01-12'));
if(count($events)!==1 || current($events)->need('datetime_end')!=='2027-01-10 00:00:00') throw new RuntimeException('Single block or midnight handling wrong');
echo "Blocking rule tests passed\n";
