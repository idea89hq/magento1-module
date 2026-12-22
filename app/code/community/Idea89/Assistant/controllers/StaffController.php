<?php
declare(strict_types=1);
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

/**
 * Staff order endpoint (contract: docs/live-chat/staff-order-endpoint.md).
 *
 *   GET idea89/staff/order?pass=<pass>
 *
 * A team member's browser calls this from the idea89 dashboard with a
 * 2-minute signed pass. Order data goes store → that browser only.
 *
 * Every failure of the pass checks, and "no such order", returns the same
 * 404 {"error":"order_not_found"}. Only the rate limit differs (429).
 * No cookies or sessions are read or set.
 */
class Idea89_Assistant_StaffController extends Mage_Core_Controller_Front_Action
{
    public function orderAction()
    {
        $origin = (string) ($this->getRequest()->getHeader('Origin') ?: '');
        $originOk = Idea89_Assistant_Model_StaffOrderPass::isAllowedOrigin(
            $origin,
            (bool) Mage::getIsDeveloperMode()
        );

        // Check 1: feature on, secret and API key configured.
        /** @var Idea89_Assistant_Model_OrderTrackingConfig $config */
        $config = Mage::getModel('idea89_assistant/orderTrackingConfig');
        /** @var Idea89_Assistant_Model_PersonalizationConfig $personalization */
        $personalization = Mage::getModel('idea89_assistant/personalizationConfig');
        $secret = (string) $personalization->getSigningSecret();
        $apiKey = (string) $personalization->getApiKey();
        if (!$config->isEnabled() || $secret === '' || $apiKey === '') {
            $this->_notFound($originOk ? $origin : null, 'rejected');
            return;
        }

        // Check 2: Origin.
        if (!$originOk) {
            $this->_notFound(null, 'rejected');
            return;
        }

        // Checks 3-5: pass.
        $pass = $this->getRequest()->getParam('pass');
        /** @var Idea89_Assistant_Model_StaffOrderPass $verifier */
        $verifier = Mage::getModel('idea89_assistant/staffOrderPass');
        $payload  = is_string($pass) ? $verifier->verify($pass, $secret, $apiKey, time()) : null;
        if ($payload === null) {
            $this->_notFound($origin, 'rejected');
            return;
        }

        $orderRef = (string) $payload['order_ref'];
        $member   = $this->_logSafe($payload['member'] ?? '');

        // Check 6: store-wide rate limit.
        /** @var Idea89_Assistant_Model_StaffOrderRateLimit $limiter */
        $limiter = Mage::getModel('idea89_assistant/staffOrderRateLimit');
        $gate    = $limiter->check();
        if (!$gate['allowed']) {
            $this->_log('rate_limited', $orderRef, $member);
            $this->_headers($origin);
            $this->getResponse()->setHeader('Retry-After', (string) $gate['retry_after'], true);
            $this->_send(['error' => 'rate_limited', 'retry_after' => $gate['retry_after']], 429);
            return;
        }

        $storeId = (int) Mage::app()->getStore()->getId();
        try {
            /** @var Mage_Sales_Model_Order $order */
            $order = Mage::getModel('sales/order')->loadByIncrementId($orderRef);
        } catch (\Throwable $e) {
            $order = null;
        }
        if (!$order || !$order->getId() || (int) $order->getStoreId() !== $storeId) {
            $this->_log('not_found', $orderRef, $member);
            $this->_headers($origin);
            $this->_send(['error' => 'order_not_found'], 404);
            return;
        }

        $emailHash = isset($payload['email_hash']) && is_string($payload['email_hash']) ? $payload['email_hash'] : null;
        $shipHash  = isset($payload['ship_hash']) && is_string($payload['ship_hash']) ? $payload['ship_hash'] : null;

        /** @var Idea89_Assistant_Model_OrderSanitizer $sanitizer */
        $sanitizer = Mage::getModel('idea89_assistant/orderSanitizer');
        $data = $sanitizer->sanitizeForStaff($order, $emailHash, $shipHash);

        $this->_log('match', $orderRef, $member);
        $this->_headers($origin);
        $this->_send(['order' => $data], 200);
    }

    private function _notFound(?string $corsOrigin, string $outcome): void
    {
        $this->_log($outcome, '', '');
        $this->_headers($corsOrigin);
        $this->_send(['error' => 'order_not_found'], 404);
    }

    /** One line, outcome + order_ref + member only. Never the pass or hashes. */
    private function _log(string $outcome, string $orderRef, string $member): void
    {
        $line = '[idea89-staff-order] ' . $outcome;
        if ($orderRef !== '') {
            $line .= ' order_ref=' . $this->_logSafe($orderRef) . ' member=' . $member;
        }
        Mage::log($line, Zend_Log::INFO, 'idea89.log');
    }

    private function _logSafe($value): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9_.@-]/', '', is_scalar($value) ? (string) $value : ''), 0, 64);
    }

    private function _headers(?string $corsOrigin): void
    {
        $response = $this->getResponse();
        $response->setHeader('Content-Type', 'application/json', true);
        $response->setHeader('Cache-Control', 'no-store', true);
        $response->setHeader('Vary', 'Origin', true);
        if ($corsOrigin !== null && $corsOrigin !== '') {
            $response->setHeader('Access-Control-Allow-Origin', $corsOrigin, true);
        }
    }

    private function _send(array $data, int $code): void
    {
        $this->getResponse()
            ->setHttpResponseCode($code)
            ->setBody((string) json_encode($data));
    }
}
