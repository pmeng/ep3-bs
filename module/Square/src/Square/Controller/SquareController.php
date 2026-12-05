<?php

namespace Square\Controller;

use Zend\Mvc\Controller\AbstractActionController;

class SquareController extends AbstractActionController
{

    public function indexAction()
    {
        $dateStartParam = $this->params()->fromQuery('ds');
        $dateEndParam = $this->params()->fromQuery('de');
        $timeStartParam = $this->params()->fromQuery('ts');
        $timeEndParam = $this->params()->fromQuery('te');
        $squareParam = $this->params()->fromQuery('s');
        $flagParam = $this->params()->fromQuery('f');

        $serviceManager = @$this->getServiceLocator();
        $squareProductManager = $serviceManager->get('Square\Manager\SquareProductManager');
        $squareValidator = $serviceManager->get('Square\Service\SquareValidator');
        $bookingTypeService = $serviceManager->get('Booking\Service\BookingTypeService');

        $byproducts = $squareValidator->isBookable($dateStartParam, $dateEndParam, $timeStartParam, $timeEndParam, $squareParam);
        // Opening a free slot already opens the complete booking form.
        if ($byproducts['user'] && $byproducts['bookable']
            && $byproducts['square']->need('status') !== 'readonly'
            && (!$byproducts['bookingsFromUser'] || $flagParam === 'fb')) {
            return $this->forward()->dispatch('Square\Controller\Booking', ['action' => 'confirmation']);
        }
        $byproducts['validator'] = $squareValidator;
        $byproducts['bookingTypeService'] = $bookingTypeService;

        $products = $squareProductManager->getBySquare($byproducts['square']);
        $byproducts['products'] = $products;

        $byproducts['flag'] = $flagParam;

        return $this->ajaxViewModel($byproducts);
    }

}
