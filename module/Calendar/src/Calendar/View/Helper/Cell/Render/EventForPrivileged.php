<?php

namespace Calendar\View\Helper\Cell\Render;

use Zend\View\Helper\AbstractHelper;

class EventForPrivileged extends AbstractHelper
{

    public function __invoke($event)
    {
        $view = $this->getView();

        $eid = $event->need('eid');

        $cellLabel = 'Gesperrt';
        $cellUrl = $view->url('backend/event');
        $cellClass = 'cc-event cc-group-' . $eid . ' squarebox-external-link';

        return $view->calendarCellLink($cellLabel, $cellUrl, $cellClass);
    }

}