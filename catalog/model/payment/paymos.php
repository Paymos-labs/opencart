<?php

declare(strict_types=1);

namespace Opencart\Catalog\Model\Extension\Paymos\Payment;

class Paymos extends \Opencart\System\Engine\Model
{
    public function getMethods(array $address = []): array
    {
        if (!$this->config->get('payment_paymos_status')) {
            return [];
        }

        if (trim((string) $this->config->get('payment_paymos_credentials')) === '') {
            return [];
        }

        if (is_object($this->cart) && (method_exists($this->cart, 'getTotal') || isset($this->cart->getTotal))
            && (float) $this->cart->getTotal() <= 0.0) {
            return [];
        }

        $this->load->language('extension/paymos/payment/paymos');

        return [
            'code' => 'paymos',
            'name' => $this->config->get('payment_paymos_title') ?: $this->language->get('text_title'),
            'option' => [
                'paymos' => [
                    'code' => 'paymos.paymos',
                    'name' => $this->config->get('payment_paymos_title') ?: $this->language->get('text_title'),
                ],
            ],
            'sort_order' => (int) $this->config->get('payment_paymos_sort_order'),
        ];
    }
}
