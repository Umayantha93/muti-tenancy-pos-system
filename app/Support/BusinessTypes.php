<?php

namespace App\Support;

use App\Models\Bill;
use App\Models\LaborCategory;
use App\Models\ServiceAddon;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class BusinessTypes
{
    public const GARAGE = 'garage';

    public const TYRE = 'tyre';

    public const DEVICE_REPAIR = 'device_repair';

    public const AC_SERVICE = 'ac_service';

    public const CCTV = 'cctv';

    public const PAINT = 'paint';

    public const PHOTOGRAPHY = 'photography';

    public const CLOTHING = 'clothing';

    public const SALON = 'salon';

    public const COTTAGE = 'cottage';

    public const STORE = 'store';

    public const MOBILE_SHOP = 'mobile_shop';

    public const DELIVERY = 'delivery';

    public const WHOLESALE = 'wholesale';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::GARAGE, self::TYRE, self::DEVICE_REPAIR, self::AC_SERVICE, self::CCTV, self::PAINT,
            self::PHOTOGRAPHY, self::CLOTHING, self::SALON, self::COTTAGE,
            self::STORE, self::MOBILE_SHOP, self::DELIVERY, self::WHOLESALE,
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function featureMatrix(): array
    {
        $shared = ['customers', 'billing', 'bill_sms', 'bill_whatsapp', 'advance_payment', 'bill_signatures', 'bank_details', 'bill_profits', 'line_discounts', 'line_vat', 'employees_management', 'attendance', 'payroll', 'balance_sheet', 'cash_up', 'reports', 'sold_inventory_report'];
        $inventoryExtras = ['purchase_orders', 'part_fitment'];

        $garageFamily = array_merge(['admit_vehicle', 'parts_inventory', 'inventory_edit', 'suppliers', 'warranties', 'job_bookings', 'comeback_repair', ...$inventoryExtras], $shared);
        $retailFamily = array_merge(['retail_pos', 'product_catalog', 'suppliers'], $shared);
        $storeFamily = array_merge(['parts_inventory', 'inventory_edit', 'suppliers', 'repair_bills', 'warranties', ...$inventoryExtras, 'serial_inventory'], $shared);

        return [
            self::GARAGE => array_merge($garageFamily, [
                'admit_repair', 'admit_service', 'admit_combined', 'admit_paint', 'admit_photos',
                'job_board', 'owner_bill_sms', 'job_photos', 'job_videos', 'job_commissions',
                'free_service', 'show_bill_technicians',
                'service_reminders', 'service_ops_report', 'station_consumables',
                'expense_job_split', 'finance_report_export', 'owe_in_register', 'job_progress',
            ]),
            self::TYRE => $garageFamily,
            self::DEVICE_REPAIR => array_merge($garageFamily, ['serial_inventory']),
            self::AC_SERVICE => array_merge($garageFamily, [
                'admit_repair', 'admit_service', 'admit_appliance',
                'job_board', 'job_photos', 'job_videos', 'job_commissions',
                'free_service', 'show_bill_technicians',
                'service_reminders', 'service_ops_report', 'station_consumables',
                'expense_job_split', 'finance_report_export', 'owe_in_register', 'job_progress',
            ]),
            self::PAINT => array_merge($garageFamily, ['job_progress']),
            self::PHOTOGRAPHY => array_merge(['photo_bookings', 'photo_packages'], $shared),
            self::CLOTHING => array_merge($retailFamily, ['customer_display']),
            self::SALON => array_merge(['photo_bookings', 'photo_packages', 'retail_pos', 'product_catalog'], $shared),
            self::COTTAGE => array_merge(['cottage_rooms', 'cottage_stays'], $shared),
            self::STORE => $storeFamily,
            self::MOBILE_SHOP => $storeFamily,
            self::CCTV => array_merge([
                'admit_site', 'parts_inventory', 'inventory_edit', 'suppliers', 'warranties',
                'job_bookings', 'job_photos', 'job_videos', 'job_commissions', 'show_bill_technicians', 'comeback_repair',
                'serial_inventory', 'line_extra',
            ], $inventoryExtras, $shared),
            self::DELIVERY => array_merge([
                'delivery_orders', 'delivery_lorries', 'delivery_rates',
            ], array_values(array_diff($shared, ['attendance', 'payroll']))),
            self::WHOLESALE => array_merge([
                'parts_inventory', 'inventory_edit', 'suppliers', 'purchase_orders',
            ], $shared),
        ];
    }

    /**
     * Optional modules the super-admin can enable later. Not ticked on onboard.
     *
     * @return list<string>
     */
    public static function optionalFeatures(string $type): array
    {
        $inventoryExtras = ['purchase_orders', 'part_fitment'];
        $bay = ['job_bookings'];
        $whatsapp = ['bill_whatsapp', 'advance_payment', 'bill_signatures', 'bank_details'];

        return match ($type) {
            self::STORE => ['repair_bills', 'warranties', ...$inventoryExtras, 'serial_inventory', 'line_discounts', 'line_vat', 'sold_inventory_report', ...$whatsapp],
            self::MOBILE_SHOP => [...$inventoryExtras, 'serial_inventory', 'line_discounts', 'line_vat', 'sold_inventory_report', ...$whatsapp],
            self::GARAGE => [
                'owner_bill_sms', 'service_ops_report', 'job_photos', 'job_videos', 'job_commissions',
                'free_service', 'show_bill_technicians', 'line_discounts', 'line_vat', 'comeback_repair',
                'admit_combined', 'admit_paint', 'admit_photos',
                'job_board', 'job_bookings', 'service_reminders', 'station_consumables',
                'expense_job_split', 'finance_report_export', 'owe_in_register', 'job_progress', 'sold_inventory_report',
                ...$inventoryExtras, 'cash_up', ...$whatsapp,
            ],
            self::TYRE => ['comeback_repair', 'sold_inventory_report', ...$bay, ...$inventoryExtras, 'cash_up', 'line_discounts', 'line_vat', ...$whatsapp],
            self::PAINT => ['comeback_repair', 'sold_inventory_report', 'job_progress', ...$bay, ...$inventoryExtras, 'cash_up', 'line_discounts', 'line_vat', ...$whatsapp],
            self::DEVICE_REPAIR => ['comeback_repair', 'sold_inventory_report', ...$bay, ...$inventoryExtras, 'serial_inventory', 'cash_up', 'line_discounts', 'line_vat', ...$whatsapp],
            self::AC_SERVICE => [
                'job_photos', 'job_videos', 'job_commissions',
                'free_service', 'show_bill_technicians', 'line_discounts', 'line_vat', 'comeback_repair',
                'job_board', 'job_bookings', 'service_reminders', 'station_consumables',
                'service_ops_report', 'expense_job_split', 'finance_report_export', 'owe_in_register', 'job_progress', 'sold_inventory_report',
                ...$inventoryExtras, 'cash_up', ...$whatsapp,
            ],
            self::CLOTHING => ['customer_display', 'cash_up', 'line_discounts', 'line_vat', 'sold_inventory_report', ...$whatsapp],
            self::CCTV => [
                'job_photos', 'job_videos', 'job_commissions', 'show_bill_technicians', 'comeback_repair',
                'line_discounts', 'line_vat', 'line_extra', 'job_bookings', 'serial_inventory', 'sold_inventory_report',
                ...$inventoryExtras, 'cash_up', ...$whatsapp,
            ],
            self::DELIVERY => ['cash_up', 'line_discounts', 'line_vat', 'sold_inventory_report', 'bill_profits', ...$whatsapp],
            self::WHOLESALE => ['line_discounts', 'line_vat', ...$whatsapp],
            default => ['cash_up', 'line_discounts', 'line_vat', 'sold_inventory_report', ...$whatsapp],
        };
    }

    /**
     * @return list<string>
     */
    public static function defaults(string $type): array
    {
        $all = self::featureMatrix()[$type] ?? ['customers', 'billing', 'balance_sheet', 'reports'];

        return array_values(array_diff($all, self::optionalFeatures($type)));
    }

    /**
     * @return list<string>
     */
    public static function featuresForType(?string $type): array
    {
        if ($type && isset(self::featureMatrix()[$type])) {
            return self::featureMatrix()[$type];
        }

        return array_values(array_unique(array_merge(...array_values(self::featureMatrix()))));
    }

    public static function billPrefix(string $type): string
    {
        return match ($type) {
            self::PHOTOGRAPHY, self::SALON => 'ORD',
            self::CLOTHING, self::STORE, self::MOBILE_SHOP => 'SALE',
            self::COTTAGE => 'STAY',
            self::DELIVERY => 'DLV',
            self::WHOLESALE => 'WHL',
            self::DEVICE_REPAIR => 'REP',
            default => 'JOB',
        };
    }

    public static function normalizeLegacy(string $type): string
    {
        return match ($type) {
            'shop', 'supermarket' => self::CLOTHING,
            'bike', 'three_wheel', 'auto_ac', 'detailing', 'tyre_shop' => self::TYRE,
            'phone_repair', 'appliance' => self::DEVICE_REPAIR,
            'communications', 'phone_shop' => self::MOBILE_SHOP,
            'parts_shop' => self::STORE,
            'spa', 'barber' => self::SALON,
            default => in_array($type, self::all(), true) ? $type : self::GARAGE,
        };
    }

    /**
     * Display-only plan labels for tenants.plan (does not gate features).
     *
     * @return list<string>
     */
    public static function plans(): array
    {
        return [
            'garage-pro',
            'paint-pro',
            'studio-pro',
            'retail-pro',
            'store-pro',
            'stay-pro',
            'salon-pro',
            'repair-pro',
            'ac-pro',
            'cctv-pro',
            'mobile-pro',
            'haul-pro',
            'wholesale-pro',
            'Growth',
            'Trial',
            'Custom',
        ];
    }

    /**
     * @return list<string>
     */
    public static function paymentPlans(): array
    {
        return ['monthly', 'yearly'];
    }

    public static function defaultPlan(string $businessType): string
    {
        return match ($businessType) {
            self::PHOTOGRAPHY => 'studio-pro',
            self::CLOTHING => 'retail-pro',
            self::STORE => 'store-pro',
            self::MOBILE_SHOP => 'mobile-pro',
            self::COTTAGE => 'stay-pro',
            self::SALON => 'salon-pro',
            self::DEVICE_REPAIR => 'repair-pro',
            self::AC_SERVICE => 'ac-pro',
            self::CCTV => 'cctv-pro',
            self::PAINT => 'paint-pro',
            self::DELIVERY => 'haul-pro',
            self::WHOLESALE => 'wholesale-pro',
            default => 'garage-pro',
        };
    }

    /**
     * Bill line types shown in the UI for each business.
     *
     * @return list<array{value: string, label: string, kind: string, allow_qty?: bool}>
     */
    public static function billItemTypes(string $businessType): array
    {
        return match ($businessType) {
            self::SALON => [
                ['value' => 'session', 'label' => 'Service', 'kind' => 'charge'],
                ['value' => 'package', 'label' => 'Package', 'kind' => 'charge'],
                ['value' => 'product', 'label' => 'Retail product', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'addon', 'label' => 'Add-on', 'kind' => 'charge'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::PHOTOGRAPHY => [
                ['value' => 'session', 'label' => 'Session / shoot', 'kind' => 'charge'],
                ['value' => 'package', 'label' => 'Package', 'kind' => 'charge'],
                ['value' => 'print', 'label' => 'Prints / products', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'addon', 'label' => 'Add-on', 'kind' => 'charge'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::CLOTHING => [
                ['value' => 'product', 'label' => 'Clothing item', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'alteration', 'label' => 'Alteration', 'kind' => 'charge'],
                ['value' => 'charge', 'label' => 'Other charge', 'kind' => 'charge'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::STORE, self::MOBILE_SHOP => [
                ['value' => 'part', 'label' => 'Item', 'kind' => 'stock', 'allow_qty' => true],
                ['value' => 'charge', 'label' => 'Quick job', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'labor', 'label' => 'Repair', 'kind' => 'charge'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::COTTAGE => [
                ['value' => 'room', 'label' => 'Room night', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'amenity', 'label' => 'Amenity / extras', 'kind' => 'charge'],
                ['value' => 'meal', 'label' => 'Meals', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::TYRE => [
                ['value' => 'labor', 'label' => 'Labor', 'kind' => 'charge'],
                ['value' => 'part', 'label' => 'Tyre / part', 'kind' => 'stock'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::DEVICE_REPAIR => [
                ['value' => 'labor', 'label' => 'Labor', 'kind' => 'charge'],
                ['value' => 'part', 'label' => 'Spare', 'kind' => 'stock'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::AC_SERVICE => [
                ['value' => 'labor', 'label' => 'Labor', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'part', 'label' => 'Inventory', 'kind' => 'stock'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::CCTV => [
                ['value' => 'labor', 'label' => 'Labor', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'part', 'label' => 'Inventory', 'kind' => 'stock'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::PAINT => [
                ['value' => 'labor', 'label' => 'Labor', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'part', 'label' => 'Color / material', 'kind' => 'stock'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::DELIVERY => [
                ['value' => 'freight', 'label' => 'Freight', 'kind' => 'charge'],
                ['value' => 'charge', 'label' => 'Other charge', 'kind' => 'charge'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            self::WHOLESALE => [
                ['value' => 'part', 'label' => 'Item', 'kind' => 'stock', 'allow_qty' => true],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
            default => [
                ['value' => 'labor', 'label' => 'Labor', 'kind' => 'charge', 'allow_qty' => true],
                ['value' => 'part', 'label' => 'Inventory', 'kind' => 'stock'],
                ['value' => 'discount', 'label' => 'Discount', 'kind' => 'discount'],
            ],
        };
    }

    /**
     * @return list<string>
     */
    public static function chargeItemTypes(): array
    {
        return [
            'labor', 'charge', 'part', 'service', 'service_addon',
            'session', 'package', 'print', 'addon',
            'product', 'alteration',
            'room', 'amenity', 'meal', 'freight',
        ];
    }

    /**
     * @return list<string>
     */
    public static function discountItemTypes(): array
    {
        return ['discount'];
    }

    /**
     * @return list<string>
     */
    public static function allowedBillItemTypes(string $businessType): array
    {
        $values = collect(self::billItemTypes($businessType))->pluck('value')->all();
        if (self::usesVehicleJobs($businessType) || self::usesStoreCounter($businessType) || self::usesSiteJobs($businessType)) {
            $values[] = 'customer_part';
        }
        if (self::usesVehicleJobs($businessType)) {
            $values[] = 'charge';
            $values[] = 'service_addon';
        }

        return array_values(array_unique($values));
    }

    public static function usesVehicleJobs(string $type): bool
    {
        return in_array($type, [self::GARAGE, self::TYRE, self::DEVICE_REPAIR, self::AC_SERVICE, self::PAINT], true);
    }

    public static function usesLaborCatalog(string $type): bool
    {
        return in_array($type, [self::GARAGE, self::PAINT, self::AC_SERVICE, self::CCTV], true);
    }

    public static function usesSiteJobs(string $type): bool
    {
        return $type === self::CCTV;
    }

    public static function usesServiceAddonWorkspace(string $type): bool
    {
        return in_array($type, [self::GARAGE, self::PAINT, self::AC_SERVICE], true);
    }

    public static function usesStoreCounter(string $type): bool
    {
        return in_array($type, [self::STORE, self::MOBILE_SHOP, self::WHOLESALE], true);
    }

    /**
     * Paint is 250 or below. Wholesale is under 50. Every other business is 5 or below.
     *
     * @return array{0: string, 1: int}
     */
    public static function lowStockBound(string $type): array
    {
        return match (self::normalizeLegacy($type)) {
            self::WHOLESALE => ['<', 50],
            self::PAINT => ['<=', 250],
            default => ['<=', 5],
        };
    }

    public static function isLowStock(string $type, float|int|string $qty): bool
    {
        [$operator, $bound] = self::lowStockBound($type);
        $qty = (float) $qty;

        return $operator === '<' ? $qty < $bound : $qty <= $bound;
    }

    public static function usesCounterHome(string $type): bool
    {
        return in_array($type, [self::STORE, self::MOBILE_SHOP], true);
    }

    public static function usesDeviceJobs(string $type): bool
    {
        return $type === self::DEVICE_REPAIR;
    }

    public static function usesAdmitKindSplit(string $type): bool
    {
        return in_array($type, [self::GARAGE, self::AC_SERVICE], true);
    }

    /**
     * @return list<string>
     */
    /**
     * @return array<string, string>
     */
    public static function applianceTypeLabels(): array
    {
        return [
            'split_ac' => 'Split AC',
            'window_ac' => 'Window AC',
            'cassette' => 'Cassette AC',
            'fridge' => 'Fridge',
            'freezer' => 'Freezer',
            'other' => 'Other',
        ];
    }

    /**
     * @return list<string>
     */
    public static function applianceTypes(): array
    {
        return array_keys(self::applianceTypeLabels());
    }

    public static function billItemKind(string $type): string
    {
        if (in_array($type, self::discountItemTypes(), true)) {
            return 'discount';
        }
        if (in_array($type, ['part', 'customer_part'], true)) {
            return 'stock';
        }

        return 'charge';
    }

    /**
     * Job card / bill line order: inventory parts, other charges, labor, then discount.
     */
    public static function billItemDisplayOrderSql(string $column = 'bill_items.type'): string
    {
        return "CASE {$column}
            WHEN 'part' THEN 1
            WHEN 'customer_part' THEN 1
            WHEN 'labor' THEN 3
            WHEN 'discount' THEN 4
            ELSE 2
        END";
    }

    public static function billItemLabel(string $type): string
    {
        foreach (self::all() as $businessType) {
            foreach (self::billItemTypes($businessType) as $item) {
                if ($item['value'] === $type) {
                    return $item['label'];
                }
            }
        }

        return match ($type) {
            'customer_part' => 'Customer part',
            'service' => 'Service',
            'service_addon' => 'Service',
            'charge' => 'Service / charge',
            default => str($type)->replace('_', ' ')->title()->toString(),
        };
    }

    /**
     * Nested ticks on the super-admin / staff feature plan. Child => parent.
     *
     * @return array<string, string>
     */
    public static function nestedUnder(): array
    {
        return [
            'admit_repair' => 'admit_vehicle',
            'admit_service' => 'admit_vehicle',
            'admit_combined' => 'admit_vehicle',
            'admit_paint' => 'admit_vehicle',
            'admit_photos' => 'admit_vehicle',
            'admit_appliance' => 'admit_vehicle',
            'job_board' => 'admit_vehicle',
            'owner_bill_sms' => 'admit_vehicle',
            'job_photos' => 'billing',
            'job_progress' => 'billing',
            'job_videos' => 'billing',
            'bill_sms' => 'billing',
            'service_reminders' => 'billing',
            'job_commissions' => 'billing',
            'free_service' => 'billing',
            'comeback_repair' => 'billing',
            'show_bill_technicians' => 'billing',
            'line_discounts' => 'billing',
            'line_vat' => 'billing',
            'line_extra' => 'billing',
            'serial_inventory' => 'parts_inventory',
            'inventory_edit' => 'parts_inventory',
            'bill_whatsapp' => 'billing',
            'advance_payment' => 'billing',
            'bill_signatures' => 'billing',
            'bank_details' => 'billing',
            'customer_display' => 'retail_pos',
            'expense_job_split' => 'balance_sheet',
            'finance_report_export' => 'balance_sheet',
            'owe_in_register' => 'balance_sheet',
            'sold_inventory_report' => 'reports',
        ];
    }

    public static function parentKey(string $key): ?string
    {
        return self::nestedUnder()[$key] ?? null;
    }

    /**
     * Extra keys that must also be on for this module.
     *
     * @return list<string>
     */
    public static function requires(string $key): array
    {
        return match ($key) {
            'admit_repair', 'admit_service', 'admit_paint', 'admit_appliance', 'job_board', 'owner_bill_sms', 'admit_photos' => ['admit_vehicle'],
            'admit_combined' => ['admit_vehicle', 'admit_repair', 'admit_service'],
            'job_photos', 'job_videos', 'job_progress', 'bill_sms', 'job_commissions', 'free_service', 'comeback_repair', 'show_bill_technicians', 'line_discounts', 'line_vat', 'line_extra' => ['billing'],
            'sold_inventory_report' => ['reports'],
            'service_reminders' => ['billing', 'bill_sms', 'admit_service'],
            'service_ops_report' => ['admit_service'],
            'serial_inventory' => ['parts_inventory'],
            'inventory_edit' => ['parts_inventory'],
            'station_consumables' => ['parts_inventory'],
            'bill_whatsapp' => ['billing'],
            'advance_payment' => ['billing'],
            'bill_signatures' => ['billing'],
            'bank_details' => ['billing'],
            'customer_display' => ['retail_pos'],
            'expense_job_split', 'finance_report_export', 'owe_in_register' => ['balance_sheet'],
            default => [],
        };
    }

    /**
     * @param  list<string>  $enabled
     * @return list<string>
     */
    public static function fillGarageAdmitDefaults(string $type, array $enabled): array
    {
        if (! in_array($type, [self::GARAGE, self::AC_SERVICE], true) || ! in_array('admit_vehicle', $enabled, true)) {
            return $enabled;
        }
        $hasKind = in_array('admit_repair', $enabled, true) || in_array('admit_service', $enabled, true);
        if ($type === self::GARAGE && in_array('admit_paint', $enabled, true)) {
            $hasKind = true;
        }
        if (! $hasKind) {
            $enabled[] = 'admit_repair';
            $enabled[] = 'admit_service';
        }

        return array_values(array_unique($enabled));
    }

    /**
     * Drop children when a parent is off. Reject garage admit with neither kind.
     *
     * @param  list<string>  $enabled
     * @return list<string>
     */
    public static function normalizePlan(string $type, array $enabled, bool $rejectEmptyAdmit = true): array
    {
        $allowed = self::featuresForType($type);
        $set = array_flip(array_values(array_intersect($enabled, $allowed)));

        if (! isset($set['admit_vehicle'])) {
            unset($set['admit_repair'], $set['admit_service'], $set['admit_combined'], $set['admit_paint'], $set['admit_photos'], $set['admit_appliance'], $set['job_board'], $set['owner_bill_sms']);
        }
        if (! isset($set['admit_repair']) || ! isset($set['admit_service'])) {
            unset($set['admit_combined']);
        }
        if (! isset($set['bill_sms'])) {
            unset($set['service_reminders']);
        }
        if (! isset($set['admit_service'])) {
            unset($set['service_reminders'], $set['service_ops_report']);
        }
        if (! isset($set['parts_inventory']) && ! isset($set['product_catalog'])) {
            unset($set['serial_inventory']);
        }
        if (! isset($set['parts_inventory'])) {
            unset($set['station_consumables'], $set['inventory_edit']);
        } elseif (in_array('inventory_edit', $allowed, true)) {
            $set['inventory_edit'] = true;
        }
        if (! isset($set['retail_pos'])) {
            unset($set['customer_display']);
        }
        if (! isset($set['billing'])) {
            unset($set['bill_whatsapp'], $set['advance_payment'], $set['bill_signatures'], $set['bank_details'], $set['bill_sms'], $set['service_reminders'], $set['job_photos'], $set['job_videos'], $set['job_progress'], $set['job_commissions'], $set['free_service'], $set['comeback_repair'], $set['show_bill_technicians'], $set['line_discounts'], $set['line_vat'], $set['line_extra']);
        }
        if (! isset($set['reports'])) {
            unset($set['sold_inventory_report']);
        }
        if (! isset($set['balance_sheet'])) {
            unset($set['expense_job_split'], $set['finance_report_export'], $set['owe_in_register']);
        }

        if ($rejectEmptyAdmit && $type === self::GARAGE && isset($set['admit_vehicle'])
            && ! isset($set['admit_repair']) && ! isset($set['admit_service']) && ! isset($set['admit_paint'])) {
            throw ValidationException::withMessages([
                'features' => ['Choose Repair, Service, or Paint.'],
            ]);
        }
        if ($rejectEmptyAdmit && $type === self::AC_SERVICE && isset($set['admit_vehicle'])
            && ! isset($set['admit_repair']) && ! isset($set['admit_service'])) {
            throw ValidationException::withMessages([
                'features' => ['Choose Repair or Service.'],
            ]);
        }

        return array_keys($set);
    }

    /**
     * @return list<string>
     */
    public static function allowedJobKinds(User $user): array
    {
        $type = self::normalizeLegacy((string) ($user->tenant?->business_type ?? self::GARAGE));
        if (! self::usesAdmitKindSplit($type)) {
            return [Bill::JOB_KIND_REPAIR, Bill::JOB_KIND_SERVICE];
        }

        $kindKeys = $type === self::GARAGE
            ? ['admit_repair', 'admit_service', 'admit_paint']
            : ['admit_repair', 'admit_service'];
        $attached = $user->tenant?->features()->whereIn('features.key', $kindKeys)->pluck('features.key') ?? collect();
        if ($attached->isEmpty()) {
            return $user->canAccessFeature('admit_vehicle')
                ? [Bill::JOB_KIND_REPAIR, Bill::JOB_KIND_SERVICE]
                : [];
        }

        $kinds = [];
        if ($user->canAccessFeature('admit_repair')) {
            $kinds[] = Bill::JOB_KIND_REPAIR;
        }
        if ($user->canAccessFeature('admit_service')) {
            $kinds[] = Bill::JOB_KIND_SERVICE;
        }
        if ($user->canAccessFeature('admit_paint')) {
            $kinds[] = Bill::JOB_KIND_PAINT;
        }

        return $kinds;
    }

    public static function usesPaintWorkspace(?string $businessType, ?string $jobKind): bool
    {
        $type = self::normalizeLegacy((string) $businessType);
        if ($type === self::PAINT) {
            return true;
        }

        return $type === self::GARAGE && $jobKind === Bill::JOB_KIND_PAINT;
    }

    public static function seedPaintWorkspace(int $tenantId): void
    {
        LaborCategory::seedDefaultsFor($tenantId, self::PAINT);
        ServiceAddon::seedDefaultsFor($tenantId, self::PAINT);
    }

    public static function catalogFor(User $user, ?string $requested): string
    {
        $type = self::normalizeLegacy((string) ($user->tenant?->business_type ?? self::GARAGE));
        if ($type === self::PAINT) {
            return 'paint';
        }
        if ($type === self::AC_SERVICE) {
            return 'ac';
        }
        if ($type === self::CCTV) {
            return 'cctv';
        }
        if ($requested === 'paint') {
            abort_unless($user->canAccessFeature('admit_paint'), 403, 'Paint jobs are not enabled for this account.');

            return 'paint';
        }

        return 'garage';
    }

    public static function jobKindAllowed(User $user, ?string $kind): bool
    {
        if ($kind === null || $kind === Bill::JOB_KIND_PARTS_SALE) {
            return true;
        }
        if ($kind === Bill::JOB_KIND_PAINT) {
            $type = self::normalizeLegacy((string) ($user->tenant?->business_type ?? self::GARAGE));

            return $type === self::GARAGE && $user->canAccessFeature('admit_paint');
        }
        if ($kind === Bill::JOB_KIND_INSTALLATION) {
            $type = self::normalizeLegacy((string) ($user->tenant?->business_type ?? self::GARAGE));

            return in_array($type, [self::AC_SERVICE, self::CCTV], true);
        }
        $type = self::normalizeLegacy((string) ($user->tenant?->business_type ?? self::GARAGE));
        if ($type === self::CCTV) {
            return $kind === Bill::JOB_KIND_REPAIR;
        }
        if ($kind === Bill::JOB_KIND_BOTH) {
            $type = self::normalizeLegacy((string) ($user->tenant?->business_type ?? self::GARAGE));
            if ($type !== self::GARAGE || ! $user->canAccessFeature('admit_combined')) {
                return false;
            }
            $allowed = self::allowedJobKinds($user);

            return in_array(Bill::JOB_KIND_REPAIR, $allowed, true)
                && in_array(Bill::JOB_KIND_SERVICE, $allowed, true);
        }
        if (! in_array($kind, [Bill::JOB_KIND_REPAIR, Bill::JOB_KIND_SERVICE], true)) {
            return true;
        }

        $type = self::normalizeLegacy((string) ($user->tenant?->business_type ?? self::GARAGE));
        if (! self::usesAdmitKindSplit($type)) {
            return true;
        }

        return in_array($kind, self::allowedJobKinds($user), true);
    }

    public static function defaultJobKind(User $user, string $type): string
    {
        if (self::usesStoreCounter($type)) {
            return Bill::JOB_KIND_PARTS_SALE;
        }
        if ($type === self::CCTV) {
            return Bill::JOB_KIND_INSTALLATION;
        }
        $allowed = self::allowedJobKinds($user);
        if (count($allowed) === 1) {
            return $allowed[0];
        }

        return Bill::JOB_KIND_REPAIR;
    }
}
