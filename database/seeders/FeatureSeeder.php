<?php

namespace Database\Seeders;

use App\Models\Feature;
use Illuminate\Database\Seeder;

class FeatureSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->features() as $feature) {
            Feature::updateOrCreate(['key' => $feature['key']], $feature);
        }
    }

    /**
     * @return array<int, array{key: string, name: string, description: string, group: string, sort_order: int}>
     */
    private function features(): array
    {
        return [
            ['key' => 'admit_vehicle', 'name' => 'Admit vehicle', 'description' => 'Admit vehicles and open job cards', 'group' => 'Service Intake', 'sort_order' => 10],
            ['key' => 'admit_repair', 'name' => 'Repair jobs', 'description' => 'Mechanical repair admissions. Nested under Admit vehicle. Garage only.', 'group' => 'Service Intake', 'sort_order' => 11],
            ['key' => 'admit_service', 'name' => 'Service jobs', 'description' => 'Periodic service admissions. Nested under Admit vehicle. Garage only.', 'group' => 'Service Intake', 'sort_order' => 12],
            ['key' => 'admit_combined', 'name' => 'Repair and service', 'description' => 'Admit one job card that has both a service section and a repair section. Nested under Admit vehicle. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 12],
            ['key' => 'admit_paint', 'name' => 'Paint jobs', 'description' => 'Paint admissions on a garage: panel work, paint packages, paint labor, and colour stock. Nested under Admit vehicle. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 12],
            ['key' => 'admit_photos', 'name' => 'Admit photos', 'description' => 'Up to 5 photos when a vehicle is admitted. Nested under Admit vehicle. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 12],
            ['key' => 'admit_appliance', 'name' => 'Admit appliance', 'description' => 'Admit a fridge, split unit, or other appliance onto a job card. Nested under Admit vehicle. A/C repair shops.', 'group' => 'Service Intake', 'sort_order' => 13],
            ['key' => 'admit_site', 'name' => 'Admit site', 'description' => 'Open an installation or repair job for a home or commercial CCTV site.', 'group' => 'Service Intake', 'sort_order' => 14],
            ['key' => 'job_board', 'name' => 'Job status board', 'description' => 'Kanban of open jobs. Nested under Admit vehicle. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 13],
            ['key' => 'owner_bill_sms', 'name' => 'Owner bill SMS', 'description' => 'When staff send a bill SMS, also send a copy of the same link to the shop owner. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 14],
            ['key' => 'job_photos', 'name' => 'Job photos', 'description' => 'Up to 15 photos on a garage job. Visible on the customer bill link. Deleted after 6 months. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 15],
            ['key' => 'job_videos', 'name' => 'Job videos', 'description' => 'Up to 5 compressed clips on a garage job. Visible on the customer bill link. Deleted after 6 months. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 16],
            ['key' => 'job_commissions', 'name' => 'Job commission', 'description' => 'Commission for the team on a job card. Super admin chooses the commission type. Labor above salary counts service labor at 50% and repair labor at 100%, then pays 10% of the amount above salary. Monthly staff use their amount. Daily staff use attendance days, half days, additions, and deductions. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 33],
            ['key' => 'free_service', 'name' => 'Free service', 'description' => 'A free checkbox on each bill line. That line is not charged to the customer, and its price still counts for technician commission. Nested under Job cards. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 34],
            ['key' => 'comeback_repair', 'name' => 'Comeback repair', 'description' => 'A Comeback checkbox on the job card, between Hide amounts and SMS. Use it when a customer returns with a fault from the shop\'s own repair. The new job is free. Parts used are a shop expense, not profit. Nested under Job cards. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 38],
            ['key' => 'show_bill_technicians', 'name' => 'Technicians on the bill', 'description' => 'Print the technician on each labor and service line. Nested under Job cards. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 35],
            ['key' => 'line_discounts', 'name' => 'Line discount', 'description' => 'A discount field on each bill line, between rate and total. Flags a line that sells under cost after the discount. Nested under Job cards. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 36],
            ['key' => 'line_vat', 'name' => 'Line VAT', 'description' => 'A VAT amount on each bill line, between rate and discount. The amount is taken out of the rate. Garage bills keep that VAT on the line and do not add it to the bill summary. Owe-in bills can still set it. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 37],
            ['key' => 'line_extra', 'name' => 'Line extra', 'description' => 'An EXTRA amount on each CCTV bill line, next to discount. EXTRA adds to the line and the bill total. It does not show on the printed or shared bill. Nested under Job cards. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 38],
            ['key' => 'job_bookings', 'name' => 'Bay calendar', 'description' => 'Day view of bays, time slots, vehicles, and technicians. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 17],
            ['key' => 'photo_bookings', 'name' => 'Bookings', 'description' => 'Photography session bookings', 'group' => 'Service Intake', 'sort_order' => 17],
            ['key' => 'photo_packages', 'name' => 'Packages', 'description' => 'Photography packages and pricing', 'group' => 'Service Intake', 'sort_order' => 18],
            ['key' => 'retail_pos', 'name' => 'Point of sale', 'description' => 'Quick clothing sales at the counter', 'group' => 'Service Intake', 'sort_order' => 19],
            ['key' => 'customer_display', 'name' => 'Customer display', 'description' => 'Second screen that shows the current clothing sale to the customer. An empty sale shows the shop logo. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 29],
            ['key' => 'cottage_stays', 'name' => 'Stays', 'description' => 'Cottage bookings and check-in', 'group' => 'Service Intake', 'sort_order' => 21],
            ['key' => 'delivery_orders', 'name' => 'Orders', 'description' => 'Delivery orders: pickup, drop, distance, and the customer price.', 'group' => 'Dispatch', 'sort_order' => 12],
            ['key' => 'delivery_lorries', 'name' => 'Lorries', 'description' => 'The yard: plates, capacity, and which lorry is free.', 'group' => 'Dispatch', 'sort_order' => 13],
            ['key' => 'delivery_rates', 'name' => 'Rate card', 'description' => 'Distance bands and the charge per kilometre.', 'group' => 'Dispatch', 'sort_order' => 14],
            ['key' => 'customers', 'name' => 'Customers', 'description' => 'Customer directory and history', 'group' => 'Service Intake', 'sort_order' => 20],
            ['key' => 'billing', 'name' => 'Billing', 'description' => 'Orders, charges, and payments', 'group' => 'Service Intake', 'sort_order' => 30],
            ['key' => 'bill_sms', 'name' => 'Bill SMS', 'description' => 'Send quotation / paid bill links to customers by SMS', 'group' => 'Service Intake', 'sort_order' => 31],
            ['key' => 'bill_whatsapp', 'name' => 'WhatsApp bill share', 'description' => 'Share quotation / paid bill links with customers on WhatsApp. Nested under Billing. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 32],
            ['key' => 'advance_payment', 'name' => 'Advance payment', 'description' => 'The owner saves the shop advance-payment percent, and the full bill prints the advance note. Off until super-admin enables it. Not printed on 80 mm.', 'group' => 'Service Intake', 'sort_order' => 37],
            ['key' => 'bill_signatures', 'name' => 'Bill signatures', 'description' => 'On the full bill, print a customer signature and the business signature. Off until super-admin enables it. Not printed on 80 mm.', 'group' => 'Service Intake', 'sort_order' => 38],
            ['key' => 'bank_details', 'name' => 'Bank details', 'description' => 'The owner saves the shop bank account, and the full bill prints it under the signatures. Off until super-admin enables it. Not printed on 80 mm.', 'group' => 'Service Intake', 'sort_order' => 39],
            ['key' => 'job_progress', 'name' => 'Job progress', 'description' => 'Step-by-step job progress with a photo on each step, a Complete state, and a WhatsApp link for the customer. Garage and paint shops. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 33],
            ['key' => 'service_reminders', 'name' => '50-day SMS reminder', 'description' => 'Automatically SMS customers 50 days after a service job. Repair and combined jobs are skipped. If the server misses that day, the SMS goes out on the next run. Needs Service jobs and Bill SMS. Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 32],
            ['key' => 'bill_profits', 'name' => 'Bill Profits Analysis', 'description' => 'Bill revenue, inventory cost, and credit-bill profit reporting', 'group' => 'Service Intake', 'sort_order' => 33],
            ['key' => 'repair_bills', 'name' => 'Repair', 'description' => 'Repair bills and repair profit for stores (phones, parts counters). Off until super-admin enables it.', 'group' => 'Service Intake', 'sort_order' => 34],
            ['key' => 'warranties', 'name' => 'Warranties', 'description' => 'Add a warranty on the job or sale in months or years.', 'group' => 'Service Intake', 'sort_order' => 35],
            ['key' => 'parts_inventory', 'name' => 'Inventory', 'description' => 'Garage stock and inventory', 'group' => 'Inventory', 'sort_order' => 40],
            ['key' => 'inventory_edit', 'name' => 'Edit inventory', 'description' => 'Add, edit, and delete catalog items, including the on-hand quantity. The shop owner always has this. Staff only have it when the owner turns it on.', 'group' => 'Inventory', 'sort_order' => 48],
            ['key' => 'product_catalog', 'name' => 'Product catalog', 'description' => 'Clothing SKUs, sizes, and stock', 'group' => 'Inventory', 'sort_order' => 41],
            ['key' => 'cottage_rooms', 'name' => 'Rooms', 'description' => 'Cottage rooms and rates', 'group' => 'Inventory', 'sort_order' => 42],
            ['key' => 'suppliers', 'name' => 'Suppliers', 'description' => 'Supplier directory and goods received notes', 'group' => 'Inventory', 'sort_order' => 43],
            ['key' => 'purchase_orders', 'name' => 'Purchase orders', 'description' => 'PO, partial receive, GRN, and payables. Off until super-admin enables it.', 'group' => 'Inventory', 'sort_order' => 44],
            ['key' => 'part_fitment', 'name' => 'Part fitment / substitutes', 'description' => 'Cross-reference and vehicle fitment at the counter. Off until super-admin enables it.', 'group' => 'Inventory', 'sort_order' => 45],
            ['key' => 'serial_inventory', 'name' => 'IMEI / serial stock', 'description' => 'Unique-unit phones and devices by IMEI or serial — not a quantity bucket. For store, device repair, and mobile shops. Needs Parts or Product catalog. Off until super-admin enables it.', 'group' => 'Inventory', 'sort_order' => 46],
            ['key' => 'station_consumables', 'name' => 'Station consumables', 'description' => 'Issue bulk tins (e.g. Hypower, shampoo) to the wash bay. Stock drops when opened; cost per wash and profit are worked out from billed service addons. Off until super-admin enables it.', 'group' => 'Inventory', 'sort_order' => 47],
            ['key' => 'employees_management', 'name' => 'Team', 'description' => 'Employee profiles and records', 'group' => 'People', 'sort_order' => 50],
            ['key' => 'attendance', 'name' => 'Attendance', 'description' => 'Punch and monthly attendance', 'group' => 'People', 'sort_order' => 60],
            ['key' => 'payroll', 'name' => 'Payroll', 'description' => 'Attendance-based monthly payroll', 'group' => 'People', 'sort_order' => 70],
            ['key' => 'balance_sheet', 'name' => 'Finance', 'description' => 'Income, expenses and profit', 'group' => 'Finance', 'sort_order' => 80],
            ['key' => 'cash_up', 'name' => 'Day-end cash-up', 'description' => 'Cash, card, bank, and cheque vs drawer count per cashier and shop. Default on for stores; optional for garage.', 'group' => 'Finance', 'sort_order' => 81],
            ['key' => 'reports', 'name' => 'Reports', 'description' => 'Business reporting and trends', 'group' => 'Finance', 'sort_order' => 90],
            ['key' => 'service_ops_report', 'name' => 'Service operations report', 'description' => 'Count billed garage service addons (sold qty vs inside full service) with revenue. Off until super-admin enables it.', 'group' => 'Finance', 'sort_order' => 91],
            ['key' => 'expense_job_split', 'name' => 'Repair / service expenses', 'description' => 'Every new expense must be tagged Repair or Service, and Finance shows the two totals separately. Garage only. Off until super-admin enables it.', 'group' => 'Finance', 'sort_order' => 92],
            ['key' => 'finance_report_export', 'name' => 'Finance report download', 'description' => 'Download the monthly Finance report as Excel or PDF — daily table only, or full with every day\'s detail lines. Garage only. Off until super-admin enables it.', 'group' => 'Finance', 'sort_order' => 93],
            ['key' => 'owe_in_register', 'name' => 'Owe-in register', 'description' => 'On Finance, list customers who still owe, filter that total by due date, and download a PDF with name, phone, vehicle, and amount. Garage only. Off until super-admin enables it.', 'group' => 'Finance', 'sort_order' => 94],
            ['key' => 'sold_inventory_report', 'name' => 'Sold inventory report', 'description' => 'On Reports, list inventory sold on bills with quantity and income, call out the most sold items, and download PDF or Excel. The normal report has no date column. The full report adds the date. Off until super-admin enables it.', 'group' => 'Finance', 'sort_order' => 95],
        ];
    }
}
