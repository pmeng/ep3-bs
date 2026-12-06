<?php

namespace Square\View\Helper;

use Square\Entity\Square;
use Square\Manager\SquareProductManager;
use Zend\View\Helper\AbstractHelper;

class ProductChoice extends AbstractHelper
{

    protected $squareProductManager;

    public function __construct(SquareProductManager $squareProductManager)
    {
        $this->squareProductManager = $squareProductManager;
    }

    public function __invoke(Square $square, \DateTime $dateStart, array $selected = [])
    {
        $products = $this->squareProductManager->getBySquare($square);

        if (! $products) {
            return null;
        }

        $view = $this->getView();
        $html = '';

        foreach ($products as $product) {

            /* Validate product date range */

            if (! $product->isAvailableOn($dateStart)) {
                continue;
            }

            /* Render product */

            $html .= '<tr>';

            $spid = $product->need('spid');

            $amount = isset($selected[$spid]) ? (int) $selected[$spid]->needExtra('amount') : 0;
            $fieldName = ' name="bf-equipment[' . $spid . ']"';
            $quantityOptions = array_map('trim', explode(',', $product->need('options')));

            $html .= '<td>';
            if ($product->isHourly() || $quantityOptions === ['1']) {
                $html .= '<input type="checkbox" id="sb-product-' . $spid . '" class="sb-product" data-spid="' . $spid . '"' . $fieldName . ' value="1"' . ($amount === 1 ? ' checked' : '') . '>';
            } else {
                $html .= '<select id="sb-product-' . $spid . '" class="sb-product" data-spid="' . $spid . '"' . $fieldName . '>';
                $html .= '<option value="0"' . ($amount === 0 ? ' selected' : '') . '>' . $view->t('None') . '</option>';
                foreach ($quantityOptions as $quantityOption) {
                    $html .= '<option value="' . (int) $quantityOption . '"' . ($amount === (int) $quantityOption ? ' selected' : '') . '>' . (int) $quantityOption . '</option>';
                }
                $html .= '</select>';
            }
            $html .= '</td>';

            $html .= '<td style="max-width: 384px; padding-left: 16px; border-left: solid 1px #CCC; border-right: solid 1px #CCC;">';
            $html .= '<div class="large-text"><label for="sb-product-' . $spid . '">' . $product->need('name') . '</label></div>';

            if ($product->get('description')) {
                $html .= '<div class="separator-tiny"></div>';
                $html .= '<div>' . $product->get('description') . '</div>';
            }

            $html .= '</td>';

            $html .= '<td style="padding-left: 16px;">';
            $price = $product->priceOn($dateStart);
            $gross = $product->need('gross');
            if (! $gross) {
                $price = round($price * (1 + $product->need('rate') / 100));
                $gross = 1;
            }
            $html .= $view->priceFormat($price, $product->need('rate'), $gross, null, null, $product->isHourly() ? 'per hour' : 'per item');
            $html .= '</td>';

            $html .= '</tr>';
        }

        if ($html) {
            $html = sprintf('<table class="default-table">%s</table>', $html);
        }

        return $html;
    }

}