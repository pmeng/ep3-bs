<?php

namespace Calendar\View\Helper\Cell\Render;

use Zend\View\Helper\AbstractHelper;

class Event extends AbstractHelper
{

    public function __invoke($user, $event, array $cellLinkParams)
    {
        $view=$this->getView();
        if ($user && $user->can('admin.event')) return $view->calendarCellRenderEventForPrivileged($event);
        return '<span class="calendar-cell cc-over">Gesperrt</span>';
    }
}
