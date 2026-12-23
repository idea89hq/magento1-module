<?php
declare(strict_types=1);
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

/**
 * PII-safe serializer for Magento order objects. The privacy model keeps
 * order data in the shopper's browser and the merchant's storefront,
 * but the JSON shape the controllers return still needs to be strictly
 * minimal — even an XSS / open-tab attacker reading the response should
 * only see what the customer is allowed to know about themselves.
 *
 * ALWAYS EXCLUDED:
 *   - customer_id
 *   - full email / billing_email / customer_email
 *   - billing or shipping addresses (any field)
 *   - payment information (method, last4, transaction IDs, …)
 *   - per-item prices, discounts, subtotals
 *   - admin comment history / internal notes
 *   - tax / shipping cost breakdowns
 *   - any field starting with `customer_` or `payment_`
 *
 * ALWAYS INCLUDED:
 *   - increment_id (the customer-visible order number)
 *   - placed_at (ISO 8601 UTC)
 *   - status (canonical, see mapStatus)
 *   - status_label (Magento's display string for this status)
 *   - total_formatted (single currency-aware string, no breakdown)
 *   - shipping method title
 *   - item titles + qty (no prices, no SKUs, no images)
 *   - tracking entries (carrier + number + URL) — only in detail mode
 *
 * M2→M1 substitutions:
 *   OrderInterface           → Mage_Sales_Model_Order (positional, typed)
 *   PriceCurrencyInterface   → Mage_Directory_Model_Currency via Mage::getModel()
 *   Constructor DI removed   → static Mage:: accessors
 *   Named arg sanitize(detail:true) → positional sanitize($order, true)
 */
class Idea89_Assistant_Model_OrderSanitizer
{
    /**
     * Canonical statuses surfaced to the widget. Maps from Magento's
     * many internal status codes down to a small, UI-stable set so the
     * status pill has consistent colour semantics across merchants.
     */
    private const STATUS_MAP = [
        'pending'         => 'pending',
        'pending_payment' => 'pending',
        'payment_review'  => 'holding',
        'holded'          => 'holding',
        'processing'      => 'processing',
        'fraud'           => 'holding',
        'complete'        => 'complete',
        'closed'          => 'refunded',
        'canceled'        => 'cancelled',
    ];

    /**
     * Slim shape (detail=false): increment_id + placed_at + status + status_label +
     * total_formatted + item_count + shipping_method.
     * Detail shape (detail=true): all of the above + items[] + tracking[].
     *
     * @return array<string, mixed>
     */
    public function sanitize(Mage_Sales_Model_Order $order, bool $detail = false): array
    {
        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $items[] = [
                'name' => (string) $item->getName(),
                'qty'  => (int) $item->getQtyOrdered(),
            ];
        }

        $createdAt = (string) $order->getCreatedAt();
        // Magento stores created_at in store timezone-stamped string format.
        // Force to ISO 8601 UTC so the widget doesn't need to guess.
        $placedAt = $createdAt !== ''
            ? gmdate('c', (int) strtotime($createdAt))
            : null;

        $status = (string) $order->getStatus();

        $base = [
            'increment_id'   => (string) $order->getIncrementId(),
            'placed_at'      => $placedAt,
            'status'         => self::mapStatus($status),
            'status_label'   => (string) ($order->getStatusLabel() ?: ucfirst($status)),
            'total_formatted' => $this->formatTotal($order),
            'item_count'     => count($items),
            'shipping_method' => (string) ($order->getShippingDescription() ?? ''),
        ];

        if (!$detail) {
            // List view — slim shape, no items, no tracking. Status colour
            // pill + identifier is enough for the picker UX.
            return $base;
        }

        // Detail view — add the line items + tracking blob, still no
        // prices, no SKUs, no addresses.
        $base['items']    = $items;
        $base['tracking'] = $this->extractTracking($order);
        return $base;
    }

    /**
     * Staff shape for idea89/staff/order (contract:
     * docs/live-chat/staff-order-endpoint.md). Separate from sanitize() so the
     * shopper responses are unchanged. Never returns email, names, addresses,
     * phone, payment data, comments or history comments; the email and
     * postcode are only ever compared by hash.
     *
     * @return array<string, mixed>
     */
    public function sanitizeForStaff(Mage_Sales_Model_Order $order, ?string $emailHash, ?string $shipHash): array
    {
        $currencyCode = (string) $order->getOrderCurrencyCode();
        $createdAt    = (string) $order->getCreatedAt();
        $status       = (string) $order->getStatus();

        $discount = $order->getDiscountAmount();
        $discountFormatted = null;
        if (is_numeric($discount) && abs((float) $discount) > 0.0001) {
            $discountFormatted = '-' . $this->formatMoney(abs((float) $discount), $currencyCode);
        }

        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $productId = $item->getProductId();
            [$url, $image] = $this->productLinks($productId);
            $items[] = [
                'name'                => (string) $item->getName(),
                'sku'                 => (string) $item->getSku(),
                'qty'                 => (int) $item->getQtyOrdered(),
                'price_formatted'     => $this->formatMoney($item->getPrice(), $currencyCode),
                'row_total_formatted' => $this->formatMoney($item->getRowTotal(), $currencyCode),
                'product_id'          => $productId ? (string) $productId : null,
                'url'                 => $url,
                'image'               => $image,
            ];
        }

        return [
            'increment_id'       => (string) $order->getIncrementId(),
            'status'             => self::mapStatus($status),
            'status_label'       => (string) ($order->getStatusLabel() ?: ucfirst($status)),
            'placed_at'          => $createdAt !== '' ? gmdate('c', (int) strtotime($createdAt . ' UTC')) : null,
            'currency'           => $currencyCode,
            'subtotal_formatted' => $this->formatMoney($order->getSubtotal(), $currencyCode),
            'shipping_formatted' => $this->formatMoney($order->getShippingAmount(), $currencyCode),
            'discount_formatted' => $discountFormatted,
            'total_formatted'    => $this->formatTotal($order),
            'shipping_method'    => (string) ($order->getShippingDescription() ?? ''),
            'items'              => $items,
            'tracking'           => $this->extractTracking($order),
            'history'            => $this->staffHistory($order),
            'email_match'        => $this->emailMatch($order, $emailHash),
            'ship_match'         => $this->shipMatch($order, $shipHash),
            'admin_url'          => $this->adminUrl($order),
        ];
    }

    private function emailMatch(Mage_Sales_Model_Order $order, ?string $emailHash): string
    {
        if ($emailHash === null) {
            return 'not_given';
        }
        $actual = Idea89_Assistant_Model_StaffOrderPass::hashEmail((string) $order->getCustomerEmail());
        return hash_equals($actual, strtolower($emailHash)) ? 'yes' : 'no';
    }

    private function shipMatch(Mage_Sales_Model_Order $order, ?string $shipHash): string
    {
        if ($shipHash === null) {
            return 'not_given';
        }
        $address = $order->getShippingAddress();
        if (!$address) {
            return 'not_given';
        }
        $actual = Idea89_Assistant_Model_StaffOrderPass::hashPostcode((string) $address->getPostcode());
        return hash_equals($actual, strtolower($shipHash)) ? 'yes' : 'no';
    }

    /**
     * Status changes only, oldest first, at most 20 (the most recent 20).
     * Comments are never read.
     *
     * @return array<int, array{status_label:string,at:string|null}>
     */
    private function staffHistory(Mage_Sales_Model_Order $order): array
    {
        $rows = [];
        foreach ($order->getStatusHistoryCollection() as $entry) {
            $status = (string) $entry->getStatus();
            if ($status === '') {
                continue;
            }
            $created = (string) $entry->getCreatedAt();
            $rows[]  = [
                'status' => $status,
                'ts'     => $created !== '' ? (int) strtotime($created . ' UTC') : 0,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);

        $history = [];
        $last    = null;
        foreach ($rows as $row) {
            if ($row['status'] === $last) {
                continue; // a comment on the same status, not a change
            }
            $last      = $row['status'];
            $history[] = [
                'status_label' => $this->statusLabel($order, $row['status']),
                'at'           => $row['ts'] > 0 ? gmdate('c', $row['ts']) : null,
            ];
        }
        // Not every change writes a history row, so the list could stop short
        // of where the order is now. The current status closes it.
        $current = (string) $order->getStatus();
        if ($current !== '' && $current !== $last) {
            $updated   = (string) $order->getUpdatedAt();
            $ts        = $updated !== '' ? (int) strtotime($updated . ' UTC') : 0;
            $history[] = [
                'status_label' => $this->statusLabel($order, $current),
                'at'           => $ts > 0 ? gmdate('c', $ts) : null,
            ];
        }
        return array_slice($history, -20);
    }

    private function statusLabel(Mage_Sales_Model_Order $order, string $status): string
    {
        try {
            $label = $order->getConfig()->getStatusLabel($status);
        } catch (\Throwable $e) {
            $label = null;
        }
        return (string) ($label ?: ucfirst($status));
    }

    /**
     * Storefront URL and image URL for a line's product, or nulls when the
     * product is gone, disabled or not visible.
     *
     * @return array{0:string|null,1:string|null}
     */
    private function productLinks($productId): array
    {
        if (!$productId) {
            return [null, null];
        }
        try {
            /** @var Mage_Catalog_Model_Product $product */
            $product = Mage::getModel('catalog/product')->load((int) $productId);
            if (!$product || !$product->getId()
                || (int) $product->getVisibility() === Mage_Catalog_Model_Product_Visibility::VISIBILITY_NOT_VISIBLE
                || (int) $product->getStatus() !== Mage_Catalog_Model_Product_Status::STATUS_ENABLED
            ) {
                return [null, null];
            }
            $url   = (string) $product->getProductUrl();
            $file  = (string) $product->getSmallImage();
            $image = ($file !== '' && $file !== 'no_selection')
                ? (string) Mage::getModel('catalog/product_media_config')->getMediaUrl($file)
                : '';
            return [$url !== '' ? $url : null, $image !== '' ? $image : null];
        } catch (\Throwable $e) {
            return [null, null];
        }
    }

    private function adminUrl(Mage_Sales_Model_Order $order): ?string
    {
        try {
            $url = (string) Mage::helper('adminhtml')->getUrl(
                'adminhtml/sales_order/view',
                ['order_id' => (int) $order->getId(), '_nosecret' => true]
            );
        } catch (\Throwable $e) {
            return null;
        }
        return preg_match('#^https?://#i', $url) ? $url : null;
    }

    private function formatMoney($amount, string $currencyCode): string
    {
        if (!is_numeric($amount)) {
            return '';
        }
        try {
            /** @var Mage_Directory_Model_Currency $currency */
            $currency = Mage::getModel('directory/currency');
            $currency->setData('currency_code', $currencyCode);
            return (string) $currency->format((float) $amount, [], false);
        } catch (\Throwable $e) {
            return $currencyCode . ' ' . number_format((float) $amount, 2);
        }
    }

    /**
     * @return array<int, array{carrier:string,carrier_title:string,number:string,url:string|null}>
     */
    private function extractTracking(Mage_Sales_Model_Order $order): array
    {
        $tracking = [];
        /** @var Idea89_Assistant_Model_TrackingUrlResolver $resolver */
        $resolver = Mage::getModel('idea89_assistant/trackingUrlResolver');

        foreach ($order->getTracksCollection() as $track) {
            $carrier = (string) $track->getCarrierCode();
            $number  = (string) $track->getTrackNumber();
            if ($number === '') {
                continue;
            }
            // M1 track objects use Varien_Object magic; method_exists returns
            // false for magic accessors, so explicitUrl will always be '' here
            // and the resolver path is always taken — which is correct behaviour.
            $explicitUrl = method_exists($track, 'getUrl')
                ? (string) $track->getUrl()
                : '';
            $tracking[] = [
                'carrier'       => strtolower($carrier),
                'carrier_title' => (string) ($track->getTitle() ?: $carrier),
                'number'        => $number,
                'url'           => $explicitUrl !== ''
                    ? $explicitUrl
                    : $resolver->resolve($carrier, $number),
            ];
        }
        return $tracking;
    }

    private function formatTotal(Mage_Sales_Model_Order $order): string
    {
        $grand = $order->getGrandTotal();
        if (!is_numeric($grand)) {
            return '';
        }
        $currencyCode = (string) $order->getOrderCurrencyCode();
        try {
            /** @var Mage_Directory_Model_Currency $currency */
            $currency = Mage::getModel('directory/currency');
            $currency->setData('currency_code', $currencyCode);
            // format($price, $options, $includeContainer=false) → plain string, no <span>
            return (string) $currency->format((float) $grand, [], false);
        } catch (\Throwable $e) {
            // Fallback: bare numeric + code so the widget always gets something
            return $currencyCode . ' ' . number_format((float) $grand, 2);
        }
    }

    /**
     * Map Magento's status code → one of the small set the widget
     * understands. Unknown → 'processing' so the UI always renders.
     */
    public static function mapStatus(string $code): string
    {
        $key = strtolower($code);
        return self::STATUS_MAP[$key] ?? 'processing';
    }
}
