<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Authentication
    |--------------------------------------------------------------------------
    */
    'auth' => [
        'login' => 'You have logged in successfully.',
        'logout' => 'You have logged out successfully.',
        'failed' => 'Invalid email or password.',
        'throttle' => 'Too many login attempts. Please try again in :seconds seconds.',
        'password_reset_link_sent' => 'Password reset link has been sent to your email.',
        'reset' => 'Your password has been reset.',
        'confirm_password' => 'The password you entered is incorrect.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - General
    |--------------------------------------------------------------------------
    */
    'general' => [
        'created' => 'Data created successfully.',
        'updated' => 'Data updated successfully.',
        'deleted' => 'Data deleted successfully.',
        'saved' => 'Data saved successfully.',
        'error' => 'An error occurred. Please try again.',
        'not_found' => 'Data not found.',
        'required' => 'This field is required.',
        'success' => 'Operation successful.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Products
    |--------------------------------------------------------------------------
    */
    'products' => [
        'created' => 'New product added successfully.',
        'updated' => 'Product data updated successfully.',
        'deleted' => 'Product deleted successfully.',
        'not_found' => 'Product not found.',
        'import_success' => 'Product import successful. :count products imported.',
        'import_error' => 'Failed to import products. Please check file format.',
        'export_success' => 'Product export successful.',
        'barcode_generated' => 'Barcode generated successfully.',
        'stock_insufficient' => 'Insufficient stock.',
        'min_stock_reached' => 'Minimum stock reached.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Categories
    |--------------------------------------------------------------------------
    */
    'categories' => [
        'created' => 'Category added successfully.',
        'updated' => 'Category updated successfully.',
        'deleted' => 'Category deleted successfully.',
        'not_found' => 'Category not found.',
        'has_products' => 'Category cannot be deleted because it still has products.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Customers
    |--------------------------------------------------------------------------
    */
    'customers' => [
        'created' => 'Customer added successfully.',
        'updated' => 'Customer data updated successfully.',
        'deleted' => 'Customer deleted successfully.',
        'not_found' => 'Customer not found.',
        'import_success' => 'Customer import successful.',
        'import_error' => 'Failed to import customers.',
        'segments_synced' => 'Customer manual segments updated successfully.',
        'upgraded_to_member' => 'Customer upgraded to member successfully.',
        'credit_limit_not_allowed' => 'A credit limit is only for a customer who may buy on credit.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Suppliers
    |--------------------------------------------------------------------------
    */
    'suppliers' => [
        'created' => 'Supplier added successfully.',
        'updated' => 'Supplier data updated successfully.',
        'deleted' => 'Supplier deleted successfully.',
        'not_found' => 'Supplier not found.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Transactions
    |--------------------------------------------------------------------------
    */
    'transactions' => [
        'created' => 'Transaction saved successfully.',
        'product_added' => 'Product added successfully.',
        'product_not_found' => 'Product not found.',
        'stock_insufficient' => 'Insufficient stock.',
        'cart_empty' => 'Cart is empty.',
        'hold_success' => 'Transaction held: :label',
        'resume_success' => 'Transaction resumed.',
        'hold_cleared' => 'Held transaction deleted successfully.',
        'hold_not_found' => 'Held transaction not found.',
        'active_cart_exists' => 'Complete or hold the active transaction first.',
        'pending_approval' => 'Transaction awaiting supervisor approval.',
        'payment_confirmed' => 'Payment confirmed successfully.',
        'already_paid' => 'Transaction already paid.',
        'share_success' => 'Transaction shared successfully.',
        'print_success' => 'Receipt ready to print.',
        'transfer_rejected' => 'Transfer for invoice :invoice rejected. The sale can be paid another way.',
        'reject_reason_required' => 'A reason of at least 3 characters is required.',
        // #646: a short receipt on a pay-now single transfer is recorded; the rest is collected later.
        'partial_received' => 'Partial payment for invoice :invoice recorded: Rp :received of Rp :asked. The rest, Rp :rest, is collected with Pay the difference.',
        'short_receipt_needs_shift' => 'Open a shift first to record a transfer after the shift closed.',
        'short_receipt_other_outlet' => 'Open a shift at the outlet of this sale.',
        'received_at_least_one' => 'The amount received must be a whole number of at least Rp 1.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Sales Returns
    |--------------------------------------------------------------------------
    */
    'sales_returns' => [
        'created' => 'Sales return created successfully.',
        'updated' => 'Sales return updated successfully.',
        'completed' => 'Sales return completed successfully.',
        'not_found' => 'Return not found.',
        'qty_exceeded' => 'Return quantity exceeds purchase quantity.',
        'already_completed' => 'Return has already been processed.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Cashier Shifts
    |--------------------------------------------------------------------------
    */
    'cashier_shifts' => [
        'opened' => 'Shift opened successfully.',
        'closed' => 'Shift closed successfully.',
        'force_closed' => 'Shift force closed.',
        'not_found' => 'Shift not found.',
        'already_open' => 'You already have an active shift.',
        'already_closed' => 'Shift already closed.',
        'no_active_shift' => 'No active shift. Please open a shift first.',
        'has_held_carts' => 'There are held transactions. Please complete them first.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Stock Operations
    |--------------------------------------------------------------------------
    */
    'stock' => [
        'opname_created' => 'Stock opname created successfully.',
        'opname_finalized' => 'Stock opname finalized successfully.',
        'opname_updated' => 'Stock opname item updated successfully.',
        'transfer_created' => 'Stock transfer created successfully.',
        'transfer_sent' => 'Stock transfer sent successfully.',
        'transfer_received' => 'Stock transfer received successfully.',
        'transfer_cancelled' => 'Stock transfer cancelled successfully.',
        'mutation_logged' => 'Stock mutation logged successfully.',
        'insufficient_stock' => 'Insufficient stock for this operation.',
        'opname_final_edit' => 'A finalized stock opname session cannot be changed.',
        'opname_template' => [
            'headings' => ['ID', 'SKU', 'Name', 'Category', 'Unit', 'Physical stock', 'Note'],
            'finalized' => 'The stock opname session is already final.',
            'summary' => ':filled items filled, :added new items added, :missing items with a difference have no reason yet',
            'file' => [
                'required' => 'Choose the filled .xlsx file.',
                'not_xlsx' => 'The file must be an .xlsx file.',
                'too_big' => 'The file must be 2 MB or smaller.',
                'unreadable' => 'The file cannot be read as an .xlsx file.',
                'layout' => 'The columns do not match the template. Download the template from this session.',
                'too_many_rows' => 'The file has more than :max data rows.',
                'no_counted_row' => 'No row has a Physical stock filled in.',
            ],
            'row' => [
                'line' => 'Row :row: :causes',
                'more' => '...and :count more rows with errors.',
                'unknown_id' => 'Unknown product ID',
                'not_in_warehouse' => 'Product is not in this session\'s warehouse',
                'duplicate' => 'ID already appears in row :first',
                'physical' => 'Physical stock must be a whole number, 0 or more',
                'note_too_long' => 'Note is longer than 255 characters',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Purchase Orders
    |--------------------------------------------------------------------------
    */
    'purchase_orders' => [
        'created' => 'Purchase Order created successfully.',
        'placed' => 'Purchase Order placed successfully.',
        'cancelled' => 'Purchase Order cancelled successfully.',
        'not_found' => 'Purchase Order not found.',
        'cannot_cancel' => 'PO cannot be cancelled in this status.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Goods Receiving
    |--------------------------------------------------------------------------
    */
    'goods_receivings' => [
        'created' => 'Goods receiving recorded successfully.',
        'not_found' => 'Goods receiving not found.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Supplier Returns
    |--------------------------------------------------------------------------
    */
    'supplier_returns' => [
        'created' => 'Supplier return created successfully.',
        'completed' => 'Supplier return completed successfully.',
        'cancelled' => 'Supplier return cancelled successfully.',
        'not_found' => 'Supplier return not found.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Receivables
    |--------------------------------------------------------------------------
    */
    'receivables' => [
        'payment_recorded' => 'Receivable payment recorded successfully.',
        'partial_payment' => 'Partial payment successful.',
        'fully_paid' => 'Receivable fully paid.',
        'not_found' => 'Receivable not found.',
        'collection_note_updated' => 'Collection note updated successfully.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Payables
    |--------------------------------------------------------------------------
    */
    'payables' => [
        'created' => 'Supplier payable recorded successfully.',
        'payment_recorded' => 'Payable payment recorded successfully.',
        'not_found' => 'Payable not found.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Pricing Rules
    |--------------------------------------------------------------------------
    */
    'pricing_rules' => [
        'created' => 'Pricing rule created successfully.',
        'updated' => 'Pricing rule updated successfully.',
        'deleted' => 'Pricing rule deleted successfully.',
        'not_found' => 'Pricing rule not found.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Price Lists
    |--------------------------------------------------------------------------
    */
    'price_lists' => [
        'created' => 'Price list created successfully.',
        'updated' => 'Price list updated successfully.',
        'deleted' => 'Price list deleted successfully.',
        'not_found' => 'Price list not found.',
        'item_added' => 'Price list item added successfully.',
        'item_removed' => 'Price list item removed successfully.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Customer Vouchers
    |--------------------------------------------------------------------------
    */
    'vouchers' => [
        'created' => 'Voucher created successfully.',
        'updated' => 'Voucher updated successfully.',
        'deleted' => 'Voucher deleted successfully.',
        'redeemed' => 'Voucher redeemed successfully.',
        'not_found' => 'Voucher not found.',
        'expired' => 'Voucher has expired.',
        'already_used' => 'Voucher has already been used.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Customer Segments
    |--------------------------------------------------------------------------
    */
    'segments' => [
        'created' => 'Segment created successfully.',
        'updated' => 'Segment updated successfully.',
        'deleted' => 'Segment deleted successfully.',
        'member_added' => 'Customer added to segment successfully.',
        'member_removed' => 'Customer removed from segment successfully.',
        'not_found' => 'Segment not found.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - CRM Campaigns
    |--------------------------------------------------------------------------
    */
    'campaigns' => [
        'created' => 'Campaign created successfully.',
        'updated' => 'Campaign updated successfully.',
        'deleted' => 'Campaign deleted successfully.',
        'processed' => 'Campaign is being processed.',
        'cancelled' => 'Campaign cancelled successfully.',
        'mark_sent' => 'Campaign log marked as sent successfully.',
        'skip' => 'Campaign log skipped successfully.',
        'not_found' => 'Campaign not found.',
        'process_failed' => 'Failed to process campaign.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Discount Approvals
    |--------------------------------------------------------------------------
    */
    'discount_approvals' => [
        'approved' => 'Discount approved successfully.',
        'denied' => 'Discount denied successfully.',
        'not_found' => 'Request not found.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Bank Accounts
    |--------------------------------------------------------------------------
    */
    'bank_accounts' => [
        'created' => 'Bank account added successfully.',
        'updated' => 'Bank account updated successfully.',
        'deleted' => 'Bank account deleted successfully.',
        'toggled' => 'Bank account status updated successfully.',
        'order_updated' => 'Bank account order updated successfully.',
        'not_found' => 'Bank account not found.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Warehouses
    |--------------------------------------------------------------------------
    */
    'warehouses' => [
        'created' => 'Warehouse added successfully.',
        'updated' => 'Warehouse updated successfully.',
        'deleted' => 'Warehouse deleted successfully.',
        'not_found' => 'Warehouse not found.',
        'has_transactions' => 'Warehouse cannot be deleted because it has transactions.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Settings
    |--------------------------------------------------------------------------
    */
    'settings' => [
        'saved' => 'Settings saved successfully.',
        'payment_updated' => 'Payment settings updated successfully.',
        'store_updated' => 'Store profile updated successfully.',
        'printer_updated' => 'Printer settings saved successfully.',
        'loyalty_updated' => 'Loyalty settings updated successfully.',
        'target_updated' => 'Sales target updated successfully.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - WhatsApp
    |--------------------------------------------------------------------------
    */
    'whatsapp' => [
        'test_sent' => 'Test message sent successfully.',
        'test_failed' => 'Failed to send test message.',
        'connected' => 'WhatsApp connected successfully.',
        'disconnected' => 'WhatsApp disconnected successfully.',
        'qr_generated' => 'QR code generated successfully.',
        'start_failed' => 'Failed to start WhatsApp service.',
        'not_connected' => 'WhatsApp not connected.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Users & Roles
    |--------------------------------------------------------------------------
    */
    'users' => [
        'created' => 'User created successfully.',
        'updated' => 'User updated successfully.',
        'deleted' => 'User deleted successfully.',
        'password_changed' => 'Password changed successfully.',
        'not_found' => 'User not found.',
        'cannot_delete_self' => 'You cannot delete your own account.',
    ],

    'roles' => [
        'created' => 'Role created successfully.',
        'updated' => 'Role updated successfully.',
        'deleted' => 'Role deleted successfully.',
        'not_found' => 'Role not found.',
        'cannot_delete_system' => 'System role cannot be deleted.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Audit Logs
    |--------------------------------------------------------------------------
    */
    'audit_logs' => [
        'access_denied' => 'You do not have permission to view audit logs.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Language
    |--------------------------------------------------------------------------
    */
    'language' => [
        'changed' => 'Language changed successfully.',
        'not_found' => 'Language not found.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation Messages - Kitchen Stations
    |--------------------------------------------------------------------------
    */
    'kitchen_stations' => [
        'name_taken' => 'A kitchen station with this name already exists.',
        'default_locked' => 'The default station (Dapur) cannot be deleted.',
    ],
    'dine_tables' => [
        'in_use_order' => 'This table still has order #:order. Finish or cancel it first.',
        'in_use_reservation' => 'This table is reserved (reservation #:reservation, :time). Mark or cancel it first.',
    ],
    'pos_table_order' => [
        'sent' => 'Order sent to :table',
        'table_unavailable' => 'This table is not available.',
        'pay_later_off' => 'Pay later is not available at this outlet. Choose pay at the counter.',
        'cart_empty' => 'The cart is empty. Add items first.',
        'raw_material' => ':product is a raw material and cannot be sold.',
    ],
    'modifiers' => [
        'field_required' => 'This field is required.',
        'whole_number' => 'Enter a whole number.',
        'too_large' => 'The value is too large.',
        'gone' => 'This choice is no longer available. Reload the page.',
        'option_needed' => 'Add at least one option.',
        'min_negative' => 'The minimum cannot be negative.',
        'min_above_max' => 'The minimum cannot be greater than the maximum.',
        'too_few_options' => 'There are fewer options than the minimum.',
        'max_below_one' => 'The maximum must be at least 1.',
        'required_min' => 'A required group needs a minimum of at least 1.',
        'price_negative' => 'The extra price cannot be negative.',
        'option_name_taken' => 'Option names must be unique within a group.',
        'one_default' => 'Only one option can be the default.',
        'default_required' => 'A required group needs one default option.',
        'component_invalid' => 'An ingredient must be a product that holds stock, not a recipe.',
        'component_duplicate' => 'An option cannot use the same ingredient twice.',
        'qty_below_one' => 'The ingredient quantity must be at least 1.',
        'raw_material' => 'A raw material cannot take modifiers.',
        'ingredient_in_use' => 'This product is an ingredient of option ":option" in modifier group ":group". Remove it from that option first.',
        'option_unavailable' => 'Option :option for :menu is no longer available.',
        'option_sold_out' => 'Option :option for :menu is sold out.',
        'group_min' => 'Group :group for :menu is incomplete (pick at least :min).',
        'group_max' => 'Group :group for :menu takes at most :max.',
        'group_unavailable' => ':menu cannot be ordered at this outlet: group :group has too few options here.',
        'note_line' => 'Note: :note',
        'default_unavailable' => ':menu: option :group is not available.',
    ],
    'outlet_bill' => [
        'service_charge_rate' => 'Service charge must be 0 to 100, with at most 2 decimals.',
        'tax_kind' => 'Tax type must be PPN or PB1.',
        'pb1_rate' => 'The PB1 rate must be 0 to 100, with at most 2 decimals.',
        'cash_rounding_unit' => 'Cash rounding must be None, 100 or 500.',
    ],

    'queue_number' => [
        'exhausted' => 'Queue numbers are used up; choose a format with more digits',
    ],

    'outlet_queue' => [
        'prefix' => 'The queue prefix must be 0 to 2 letters.',
        'digits' => 'Digits must be 2 to 4.',
        'reset_time' => 'The reset time must look like HH:MM.',
        'ready_minutes' => 'The timeout must be 1 to 120 minutes.',
    ],

    'ready_screen' => [
        'name_required' => 'The screen name is required.',
        'name_taken' => 'This screen name is already used in this outlet.',
        'language' => 'Pick Indonesian or English.',
        'limit' => 'At most 10 active screens per outlet.',
        'disabled' => 'Turn on the order-ready display in the outlet settings first.',
        'already_revoked' => 'This screen is already revoked.',
        'too_many' => 'Too many attempts. Try again shortly.',
        'created' => 'Screen created.',
        'regenerated' => 'New screen link created.',
        'revoked' => 'Screen revoked.',
    ],

    'dine_reservations' => [
        'clash' => 'This table is already reserved for :name on :time. Leave at least 2 hours between bookings.',
        'not_booked' => 'This reservation is already marked and can no longer be changed.',
        'required' => 'This field is required.',
        'invalid_phone' => 'The phone number takes 6 to 30 characters: digits, spaces, +, - or brackets.',
        'invalid_party_size' => 'The number of guests is between 1 and 100.',
        'table_unavailable' => 'This table is not available.',
        'table_has_booking' => 'This table has a reservation for :name :time — mark or cancel it first',
        'clash_at_outlet' => 'This table is already reserved by outlet :outlet on :time. Leave at least 2 hours between bookings.',
        'table_has_booking_at_outlet' => 'This table has a reservation of outlet :outlet on :time — mark or cancel it first',
    ],

    'bill_split' => [
        'has_received' => 'Bill :invoice has already received part of its payment. Collect the rest from that bill at the cashier.',
    ],

    'bill_together' => [
        'empty' => 'Choose at least two tables with an unpaid bill.',
        'changed' => 'The bill changed, reload the page.',
        'guest' => 'The guest at table :table is paying online. Take it over or wait.',
        'pending' => 'A bill is waiting for payment — finish that payment first.',
        'split' => 'A bill is in an open split. Cancel the split first.',
        'total_changed' => 'The total changed, reload the page.',
        'one_method' => 'One payment method for paying together.',
        'method' => 'Paying together accepts cash or bank transfer only.',
        'waiting' => 'This bill is waiting for a pay-together transfer to be confirmed. Confirm or cancel that transfer first.',
        'transfer_recorded' => 'Transfer recorded. Confirm it once the money arrives.',
        'transfer_confirmed' => 'Transfer confirmed. All bills are paid.',
        'transfer_cancelled' => 'Transfer cancelled. The bills can be paid another way.',
        'no_transfer' => 'No transfer is waiting.',
        'transfer_stale' => 'A bill has changed. Cancel this transfer and pay again.',
        'full_amount' => 'A transfer can only be confirmed for the full amount. Cancel it and pay another way.',
    ],
    'dine_split' => [
        'foreign_line' => 'This item is not part of the table\'s bill.',
        'qty_over' => 'The quantity is more than what is still owed on the bill.',
        'unassigned' => 'Some items are still unassigned.',
        'part_empty' => 'Each part must hold at least one item.',
        'no_items' => 'This bill has no item left to split per item. Use Bagi rata.',
        'part_zero' => 'Every part must total at least Rp 1.',
        'negative_row' => 'A part would be worth less than zero. Reassign its items or use Bagi rata.',
        'invariant' => 'The split does not match the bill. Cancel the split and make it again.',
        'already_paid' => 'Part of the bill was already paid through a split; pay the rest in full or use Bagi rata.',
        'stale' => 'The bill changed. Cancel the split and make it again.',
    ],

    'dine_move' => [
        'audit' => 'Order #:order moved from :from to :to.',
        'moved' => 'Order moved to :table.',
        'stale' => 'The order is already at table :table. Reload the page.',
        'inactive' => 'That table is not active.',
        'other_outlet' => 'That table belongs to another outlet.',
        'finished' => 'A finished order cannot be moved.',
        'guest_paying' => 'The guest is paying online. Wait for the payment or take it over.',
        'open_split' => 'This bill is in an open split. Cancel the split first.',
    ],

    'waste' => [
        'reason_required' => 'Choose a reason.',
        'item_required' => 'Choose a raw material or menu.',
        'qty_invalid' => 'The quantity must be a whole number from 1 to 1,000,000.',
        'recorded' => 'Waste recorded and the stock was taken.',
        'pending' => 'The waste is pending approval. The stock is unchanged.',
        'item_not_allowed' => 'Only raw materials and recipe menus can be recorded as waste. ":item" is neither.',
        'no_recipe' => 'The menu ":item" has no recipe yet.',
        'nothing_to_take' => 'The quantity of ":item" is too small: no ingredient would be taken.',
        'insufficient' => 'Not enough stock of :item. Available: :left.',
        'product_in_use' => 'This product cannot be deleted because it has waste records.',
        'movement' => 'Stock waste #:id.',
        'audit_recorded' => 'Waste #:id recorded.',
        'audit_pending' => 'Waste #:id is pending approval.',
        'rejected' => 'Waste rejected.',
        'cancelled' => 'Waste cancelled and the stock restored.',
        'own_record' => 'You cannot approve your own waste record; another approver must.',
        'already_handled' => 'Already handled by :name; nothing was changed.',
        'approver' => 'another approver',
        'audit_approved' => 'Waste #:id approved and the stock taken.',
        'audit_rejected' => 'Waste #:id rejected.',
        'audit_cancelled' => 'Waste #:id cancelled and the stock restored.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Customer credit: refusals and the manager exception
    |--------------------------------------------------------------------------
    */
    'credit' => [
        'credit_limit_exceeded' => 'Over the credit limit — :remaining left',
        'credit_overdue' => 'Settle the overdue receivable first',
        'awaiting' => 'Awaiting credit approval',
        'reason_required' => 'A reason of at least 3 characters is required.',
        'approved' => 'Approved',
        'denied' => 'Denied',
        'already_approved' => 'Already approved',
        'already_denied' => 'Already denied',
        'shift_closed' => "The cashier's shift is already closed.",
        'credit_revoked' => 'The customer may no longer buy on credit.',
        'pay_later_off' => 'Pay later has been switched off for this outlet',
        'cart_gone' => 'The cart is no longer there.',
        'total_changed' => 'The total changed since it was requested. Deny it and ask the cashier to request again.',
    ],

    'loyalty' => [
        'points_short' => "The customer's points are no longer enough (:n left). Try again without redeeming points, or with fewer points.",
    ],

    'fixed_costs' => [
        'created' => 'Fixed cost added.',
        'outlet' => 'Choose an outlet you can access.',
        'name_required' => 'The cost name is required.',
        'name_max' => 'The cost name may be at most 100 characters.',
        'amount' => 'The amount must be a whole number from 1 to 1,000,000,000.',
        'start_month' => 'The start month is required and cannot be before last month.',
        'end_month' => 'The end month cannot be before the start month.',
        'changed' => 'Fixed cost amount changed.',
        'ended' => 'Fixed cost ended.',
        'cancelled' => 'Fixed cost cancelled.',
        'replaced' => 'replaced',
        'month' => 'The month is required.',
        'reason_required' => 'The cancellation reason is required.',
        'reason_max' => 'The cancellation reason may be at most 255 characters.',
        'closed' => 'This fixed cost has already ended or been cancelled. Reload the page.',
        'same_amount' => 'The new amount is the same as the current one.',
        'change_month' => 'Choose this month or later. The start month of this cost can be chosen only when it is not older than last month.',
        'after_end' => 'The month cannot be after the end month.',
        'end_past' => 'The end month must be this month or later, and not before the start month.',
        'end_later' => 'Ending can only bring the end month earlier. Record an extension as a new fixed cost.',
        'cancel_old' => 'A fixed cost whose start month has passed cannot be cancelled. Use End.',
    ],

    'attendance_roster' => [
        'saved' => 'Work schedule saved.',
        'cleared' => 'Work schedule cleared.',
        'same_time' => 'The end time must differ from the start time.',
        'past' => "A schedule for a past day can't be changed.",
        'foreign_user' => 'Choose a staff member of this outlet.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation Messages
    |--------------------------------------------------------------------------
    */
    'payment_fees' => [
        'saved' => 'Payment-fee rate saved.',
        'outlet' => 'You cannot access this outlet.',
        'method' => 'Unknown payment method.',
        'rate_percent' => 'The percent must be 0 to 100, with at most two decimals.',
        'fixed_amount' => 'The fixed fee must be whole rupiah from 0 to 1,000,000.',
        'effective_from' => 'The effective date cannot be before today.',
    ],

    'validation' => [
        'required' => 'The :attribute field is required.',
        'email' => 'The :attribute must be a valid email address.',
        'min' => 'The :attribute must be at least :min characters.',
        'max' => 'The :attribute must not exceed :max characters.',
        'numeric' => 'The :attribute must be a number.',
        'unique' => 'The :attribute has already been taken.',
        'exists' => 'The selected :attribute is invalid.',
        'date' => 'The :attribute is not a valid date.',
        'integer' => 'The :attribute must be an integer.',
        'positive' => 'The :attribute must be a positive number.',
    ],
    'expense' => [
        'recorded' => 'Daily expense recorded.',
        'outlet_invalid' => 'Choose an outlet you can access.',
        'date_invalid' => 'The expense date must be between the 1st of last month and today.',
        'category_invalid' => 'Choose a category from the list.',
        'amount_invalid' => 'The amount must be a whole number from 1 to 1,000,000,000 rupiah.',
        'note_invalid' => 'The note may hold at most 255 characters.',
        'key_invalid' => 'The form is incomplete. Reload the page and try again.',
        'audit_recorded' => 'Daily expense #:id recorded.',
        'voided' => 'Daily expense voided.',
        'already_voided' => ':name already voided this expense.',
        'reason_invalid' => 'A reason is required, at most 500 characters.',
        'audit_voided' => 'Daily expense #:id voided.',
    ],
    'menu_sold_out' => [
        'refused' => ':menu is sold out today. Remove it from the cart to continue.',
        'no_outlet' => 'The cashier shift is not linked to an outlet.',
        'qr_refused' => 'Sorry, :menu has just sold out. Remove it from your order to continue.',
        'accept_refused' => 'This order has :menu, which is sold out today. Reject the order or ask the guest to change it.',
    ],
    'attendance' => [
        'clocked_in' => 'Clocked in at :time.',
        'clocked_out' => 'Clocked out at :time. Total :duration.',
        'duration' => ':h h :m min',
        'already_in' => 'You are already clocked in at :outlet since :time.',
        'not_in' => 'You are not clocked in.',
        'no_outlet' => 'Choose an active outlet before clocking in.',
        'outlet_delete_refused' => "This outlet has attendance records and can't be deleted.",
        'corrected' => 'Entry corrected.',
        'added' => 'Entry added.',
        'voided' => 'Entry voided.',
        'reason_invalid' => 'A reason of 3 to 200 characters is required.',
        'clock_out_not_after' => 'Clock-out must be after clock-in.',
        'too_long' => "One entry can't be longer than 24 hours.",
        'future' => "Times can't be in the future.",
        'overlap' => 'These times overlap another entry of :name on :date.',
        'own_entry' => 'Your own entries are corrected by another manager.',
        'voided_locked' => "This entry is voided and can't be changed.",
        'clock_out_kept' => 'A clock-out can be changed, not removed.',
        'foreign_user' => 'Choose a staff member of this outlet.',
    ],
];
