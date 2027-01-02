<?php

namespace App\Libraries;

use App\Models\Attribute;
use App\Models\Enums\Rounding_mode;
use App\Models\Item;
use App\Models\Item_kit_items;
use App\Models\Item_quantity;
use App\Models\Receiving;
use App\Models\Stock_location;

use CodeIgniter\Session\Session;
use Config\OSPOS;

/**
 * Receiving library
 *
 * Library with utilities to manage receivings
 */
class Receiving_lib
{
    /**
     * Enough decimals for quantity x pack size x price x discount, whatever the bcscale() of the settings is
     */
    private const TOTAL_SCALE = 12;

    private readonly Attribute $attribute;
    private readonly Item $item;
    private readonly Item_kit_items $item_kit_items;
    private readonly Item_quantity $item_quantity;
    private readonly Receiving $receiving;
    private readonly Stock_location $stock_location;
    private readonly Session $session;

    public function __construct()
    {
        $this->attribute = model(Attribute::class);
        $this->item = model(Item::class);
        $this->item_kit_items = model(Item_kit_items::class);
        $this->item_quantity = model(Item_quantity::class);
        $this->receiving = model(Receiving::class);
        $this->stock_location = model(Stock_location::class);

        $this->session = session();
    }

    public function get_cart(): array
    {
        if (!$this->session->get('recv_cart')) {
            $this->set_cart([]);
        }

        return $this->session->get('recv_cart');
    }

    public function set_cart(array $cart_data): void
    {
        $this->session->set('recv_cart', $cart_data);
    }

    public function empty_cart(): void
    {
        $this->session->remove('recv_cart');
    }

    public function get_supplier(): int
    {
        if (!$this->session->get('recv_supplier')) {
            $this->set_supplier(-1);
        }

        return $this->session->get('recv_supplier');
    }

    public function set_supplier(int $supplier_id): void
    {
        $this->session->set('recv_supplier', $supplier_id);
    }

    public function remove_supplier(): void
    {
        $this->session->remove('recv_supplier');
    }

    public function get_mode(): string
    {
        if (!$this->session->get('recv_mode')) {
            $this->set_mode('receive');
        }

        return $this->session->get('recv_mode');
    }

    public function set_mode(string $mode): void
    {
        $this->session->set('recv_mode', $mode);
    }

    public function clear_mode(): void
    {
        $this->session->remove('recv_mode');
    }

    public function get_stock_source(): ?int
    {
        if (!$this->session->get('recv_stock_source')) {
            $defaultId = $this->stock_location->getDefaultLocationId('receivings');
            if ($defaultId !== null) {
                $this->set_stock_source($defaultId);
            }
        }

        return $this->session->get('recv_stock_source');
    }

    public function get_comment(): string
    {
        $comment = $this->session->get('recv_comment');

        return empty($comment) ? '' : $comment;
    }

    public function set_comment(string $comment): void
    {
        $this->session->set('recv_comment', $comment);
    }

    public function clear_comment(): void
    {
        $this->session->remove('recv_comment');
    }

    public function get_reference(): string
    {
        return $this->session->get('recv_reference') ?? '';
    }

    public function set_reference(string $reference): void
    {
        $this->session->set('recv_reference', $reference);
    }

    public function clear_reference(): void
    {
        $this->session->remove('recv_reference');
    }

    public function is_print_after_sale(): bool
    {
        return $this->session->get('recv_print_after_sale') == 'true'
            || $this->session->get('recv_print_after_sale') == '1';
    }

    public function set_print_after_sale(bool $print_after_sale): void
    {
        $this->session->set('recv_print_after_sale', $print_after_sale);
    }

    public function set_stock_source(int $stockSource): void
    {
        $this->session->set('recv_stock_source', $stockSource);
    }

    public function clear_stock_source(): void
    {
        $this->session->remove('recv_stock_source');
    }

    public function get_stock_destination(): ?string
    {
        if (!$this->session->get('recv_stock_destination')) {
            $defaultId = $this->stock_location->getDefaultLocationId('receivings');
            if ($defaultId !== null) {
                $this->set_stock_destination((string) $defaultId);
            }
        }

        return $this->session->get('recv_stock_destination');
    }

    /**
     * @param string $stockDestination
     */
    public function set_stock_destination(?string $stockDestination): void
    {
        $this->session->set('recv_stock_destination', $stockDestination);
    }

    public function clear_stock_destination(): void
    {
        $this->session->remove('recv_stock_destination');
    }

    public function add_item(string $itemId, float $quantity = 1, ?int $itemLocation = null, float $discount = 0, int $discountType = 0, ?float $price = null, ?string $description = null, ?string $serialNumber = null, ?float $receivingQuantity = null, ?int $receivingId = null, bool $includeDeleted = false): bool
    {
        $config = config(OSPOS::class)->settings;
        $itemInfo = $this->item->get_info_by_id_or_number($itemId, $includeDeleted);

        if (empty($itemInfo)) {
            return false;
        }

        $itemId = $itemInfo->item_id;
        $items = $this->get_cart();

        $maxKey = 0;
        $itemAlreadyInSale = false;
        $updateKey = 0;

        foreach ($items as $item) {
            if ($maxKey <= $item['line']) {
                $maxKey = $item['line'];
            }

            if ($item['item_id'] == $itemId && $item['item_location'] == $itemLocation) {
                $itemAlreadyInSale = true;
                $updateKey = $item['line'];
            }
        }

        $insertKey = $maxKey + 1;
        $itemInfo = $this->item->getInfo((int) $itemId);

        $price = $price != null ? $price : $itemInfo->cost_price;

        if ($config['multi_pack_enabled']) {
            $itemInfo->name .= NAME_SEPARATOR . $itemInfo->pack_name;
        }

        if ($itemInfo->receiving_quantity == 0 || $itemInfo->receiving_quantity == 1) {
            $receivingQuantityChoices = [1 => 'x1'];
        } else {
            $receivingQuantityChoices = [
                to_quantity_decimals($itemInfo->receiving_quantity) => 'x' . to_quantity_decimals($itemInfo->receiving_quantity),
                1 => 'x1',
            ];
        }

        $receivingQuantity ??= $itemInfo->receiving_quantity;

        $attributeLinks = $this->attribute->get_link_values((int) $itemId, 'receiving_id', $receivingId, Attribute::SHOW_IN_RECEIVINGS)->getRowObject();

        $item = [
            $insertKey => [
                'item_id'                    => $itemId,
                'item_location'              => $itemLocation,
                'item_number'                => $itemInfo->item_number,
                'stock_name'                 => $this->stock_location->getLocationName($itemLocation),
                'line'                       => $insertKey,
                'name'                       => $itemInfo->name,
                'description'                => $description != null ? $description : $itemInfo->description,
                'serialnumber'               => $serialNumber != null ? $serialNumber : '',
                'attribute_values'           => $attributeLinks->attribute_values,
                'attribute_dtvalues'         => $attributeLinks->attribute_dtvalues,
                'allow_alt_description'      => $itemInfo->allow_alt_description,
                'is_serialized'              => $itemInfo->is_serialized,
                'quantity'                   => $quantity,
                'discount'                   => $discount,
                'discount_type'              => $discountType,
                'in_stock'                   => $this->item_quantity->get_item_quantity((int) $itemId, $itemLocation)->quantity,
                'price'                      => $price,
                'receiving_quantity'         => $receivingQuantity,
                'receiving_quantity_choices' => $receivingQuantityChoices,
                'total'                      => $this->get_item_total($quantity, $price, $discount, $discountType, $receivingQuantity),
            ],
        ];

        if ($itemAlreadyInSale) {
            // Quantities have 3 decimals, a float sum can leave a rest like 5.55e-17
            $items[$updateKey]['quantity'] = round($items[$updateKey]['quantity'] + $quantity, 3);
            $items[$updateKey]['total'] = $this->get_item_total($items[$updateKey]['quantity'], $price, $discount, $discountType, $items[$updateKey]['receiving_quantity']);
        } else {
            $items += $item;
        }

        $this->set_cart($items);

        return true;
    }

    public function edit_item($line, string $description, string $serialnumber, float $quantity, float $discount, ?int $discountType, float $price, float $receivingQuantity): bool
    {
        $items = $this->get_cart();
        if (isset($items[$line])) {
            $line = &$items[$line];
            $line['description'] = $description;
            $line['serialnumber'] = $serialnumber;
            $line['quantity'] = round($quantity, 3);
            $line['receiving_quantity'] = round($receivingQuantity, 3);
            $line['discount'] = $discount;

            if (!is_null($discountType)) {
                $line['discount_type'] = $discountType;
            }

            $line['price'] = $price;
            $line['total'] = $this->get_item_total($quantity, $price, $discount, $discountType, $receivingQuantity);
            $this->set_cart($items);
        }

        return false;
    }

    /**
     * @param $line int|string The item_number or item_id of the item to be removed from the receiving.
     */
    public function delete_item(int|string $line): void
    {
        $items = $this->get_cart();
        unset($items[$line]);
        $this->set_cart($items);
    }

    public function return_entire_receiving(int $receiptReceivingId): void
    {
        // RECV #
        $pieces = explode(' ', $receiptReceivingId);

        if (preg_match('/(RECV|KIT)/', $pieces[0])) {
            $receivingId = $pieces[1];
        } else {
            $receivingId = $this->receiving->get_receiving_by_reference($receiptReceivingId)->getRow()->receiving_id;
        }

        $this->empty_cart();
        $this->remove_supplier();
        $this->clear_comment();

        foreach ($this->receiving->get_receiving_items($receivingId)->getResult() as $row) {
            $this->add_item($row->item_id, -$row->quantity_purchased, $row->item_location, $row->discount, $row->discount_type, $row->item_unit_price, $row->description, $row->serialnumber, $row->receiving_quantity, $receivingId, true);
        }

        $this->set_supplier($this->receiving->get_supplier($receivingId)->person_id);
    }

    public function add_item_kit(string $external_item_kit_id, int $item_location, float $discount, int $discountType): void
    {
        // KIT #
        $pieces = explode(' ', $external_item_kit_id);
        $item_kit_id = count($pieces) > 1 ? $pieces[1] : $external_item_kit_id;

        foreach ($this->item_kit_items->get_info($item_kit_id) as $item_kit_item) {
            $this->add_item($item_kit_item['item_id'], $item_kit_item['quantity'], $item_location, $discount, $discountType);
        }
    }

    public function copy_entire_receiving(int $receivingId): void
    {
        $this->empty_cart();
        $this->remove_supplier();

        foreach ($this->receiving->get_receiving_items($receivingId)->getResult() as $row) {
            $this->add_item($row->item_id, $row->quantity_purchased, $row->item_location, $row->discount, $row->discount_type, $row->item_unit_price, $row->description, $row->serialnumber, $row->receiving_quantity, $receivingId, true);
        }

        $this->set_supplier((int) $this->receiving->get_supplier($receivingId)->person_id);
        // $this->set_reference($this->receiving->get_info($receivingId)->getRow()->reference);
    }

    public function clear_all(): void
    {
        $this->clear_mode();
        $this->empty_cart();
        $this->remove_supplier();
        $this->clear_comment();
        $this->clear_reference();
    }

    public function get_item_total(float $quantity, float $price, float $discount, ?int $discountType, float $receivingQuantity): string
    {
        // Both quantities have 3 decimals, so the product needs 6
        $extended_quantity = bcmul(number_format($quantity, 3, '.', ''), number_format($receivingQuantity, 3, '.', ''), 6);
        $total = bcmul($extended_quantity, $price, self::TOTAL_SCALE);
        $discount_amount = $discount;

        if ($discountType == PERCENT) {
            $discount_fraction = bcdiv($discount, 100, self::TOTAL_SCALE);
            $discount_amount = bcmul($total, $discount_fraction, self::TOTAL_SCALE);
        }

        return bcsub($total, $discount_amount, self::TOTAL_SCALE);
    }

    public function get_total(): string
    {
        $total = 0;
        foreach ($this->get_cart() as $item) {
            $total = bcadd($total, $this->get_item_total(($item['quantity']), $item['price'], $item['discount'], $item['discount_type'], $item['receiving_quantity']), self::TOTAL_SCALE);
        }

        // The line totals keep all their decimals, only the sum is rounded
        return Rounding_mode::round_number(Rounding_mode::HALF_UP, (float) $total, totals_decimals());
    }
}
