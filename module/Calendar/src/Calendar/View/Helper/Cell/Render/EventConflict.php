<?php

namespace Calendar\View\Helper\Cell\Render;

use Zend\View\Helper\AbstractHelper;

class EventConflict extends AbstractHelper
{

    public function __invoke($user, array $events, array $reservations, array $cellLinkParams)
    {
        $view = $this->getView();

        if ($user && $user->can('calendar.see-data')) {
            if ($events && $reservations) {
                return $view->calendarCellLink($this->view->t('Conflict'), $view->url('backend/booking/edit', [], $cellLinkParams), 'cc-conflict');
            }

            if (count($events) > 1) {
                return $view->calendarCellLink($this->view->t('Conflict'), $view->url('backend/event'), 'cc-conflict');
            }
        }

        if ($user) {
            foreach ($reservations as $reservation) {
                $booking=$reservation->getExtra('booking');
                if ($booking && $booking->get('uid')==$user->get('uid')) {
                    return $view->calendarCellLink('Ihre Buchung', $view->url('square', [], $cellLinkParams), 'cc-own');
                }
            }
        }
        $event = current($events);
        return $view->calendarCellRenderEvent($user, $event, $cellLinkParams);
    }

}
