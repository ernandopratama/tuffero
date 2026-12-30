<?php

// Automatic cancellation and refund emails for customers (CustomerOrderUpdate). Never include addresses, card data, or tokens.
return [
    'greeting' => 'Hello,',
    'order' => 'Order number',
    'reference' => 'Request number',
    'status' => 'Status',
    'next' => 'Next step',
    'contact' => 'Questions? Contact Tuffero customer service on WhatsApp :phone.',
    'safety' => 'Tuffero never asks for your OTP code, PIN, or password.',
    'check' => 'Check order status',
    'footer' => 'This is an automatic email from Tuffero. Please do not reply.',
    // Isi notifikasi push aplikasi toko (D-224); judulnya memakai subject pesan di bawah.
    'push_body' => 'Tap to see the details in the Tuffero app.',

    // Nama kurir di pesan resi (kode lain tampil dalam huruf besar).
    'couriers' => ['jnt' => 'J&T', 'sicepat' => 'SiCepat'],

    'messages' => [
        // Review reminder, once per order, 1 day after completion (reviews:remind). Members go to My Reviews; guests via Track Order.
        'review_reminder' => [
            'subject' => 'How was order :order? Leave a review for Tuffero',
            'status' => 'Order :order is complete. Thank you for shopping at Tuffero.',
            'next' => 'Help other shoppers with a star rating, a short review, and photos (optional). Open Track Order, enter your order number and phone number, then fill in Rate your products. Your review shows with your first name only.',
            'button' => 'Leave a review',
        ],
        'review_reminder_member' => [
            'subject' => 'How was order :order? Leave a review for Tuffero',
            'status' => 'Order :order is complete. Thank you for shopping at Tuffero.',
            'next' => 'Help other shoppers with a star rating, a short review, and photos (optional) on My Reviews after signing in. Your review shows with your first name only.',
            'button' => 'Open My Reviews',
            'path' => '/akun/penilaian',
        ],
        // Pembayaran dikonfirmasi gateway, khusus tamu (D-271); :ref berisi total yang dibayar.
        'order_paid' => [
            'subject' => 'Payment for order :order received',
            'status' => 'We have received your payment of :ref for order :order.',
            'next' => 'We will send your tracking number once the order ships. See your order status any time with the link below.',
            'reference_label' => 'Total',
        ],
        // Pesanan Selesai, khusus member (D-271).
        'order_delivered_member' => [
            'subject' => 'Order :order has been delivered',
            'status' => 'Your order :order has been delivered.',
            'next' => 'How were the products you received? Rate them on My Reviews after signing in. If there is any problem with your order, please contact us.',
            'button' => 'Open My Reviews',
            'path' => '/akun/penilaian',
        ],
        // Pesanan Selesai, khusus tamu (D-264).
        'order_delivered' => [
            'subject' => 'Order :order has been delivered',
            'status' => 'Your order :order has been delivered.',
            'next' => 'How were the products you received? Rate them with the button below. If there is any problem with your order, please contact us.',
            'button' => 'Rate Products',
        ],
        // Pesanan Dikirim dan nomor resi sudah ada (sekali per pesanan).
        'order_shipped' => [
            'subject' => 'Order :order has shipped, tracking number :ref',
            'status' => 'Order :order has been processed and shipped with :courier, tracking number :ref.',
            'next' => 'Track your parcel with the link below, or on the :courier website with the tracking number above.',
            'reference_label' => 'Tracking number',
        ],
        // Pesanan yang menunggu persetujuan (D-132) disetujui Admin Toko; :ref berisi batas bayar (D-159).
        'order_approved' => [
            'subject' => 'Order :order is approved, please pay',
            'status' => 'Order :order has been approved and can be paid before :ref.',
            'next' => 'Open the Check Order page, enter your order number and phone number, then tap Pay Now. After the deadline, the order closes automatically.',
            'reference_label' => 'Pay by',
        ],
        'cancelled_unpaid' => [
            'subject' => 'Order :order has been cancelled',
            'status' => 'Order :order was cancelled before payment.',
            'next' => 'Nothing needs to be paid. If you already paid, contact customer service so the money can be returned.',
        ],
        'cancellation_submitted' => [
            'subject' => 'Cancellation request for order :order received',
            'status' => 'Cancellation request :ref is waiting for review by customer service.',
            'next' => 'Customer service is reviewing your request and we will let you know the result. You do not need to submit it again.',
        ],
        'cancellation_approved' => [
            'subject' => 'Order :order has been cancelled',
            'status' => 'Cancellation request :ref was approved. The order is cancelled.',
            'next' => 'This order was not paid, so there is no money to return.',
        ],
        'cancellation_refund_pending' => [
            'subject' => 'Order :order cancelled, your money will be returned',
            'status' => 'Cancellation request :ref was approved. The order is cancelled and your refund is being processed.',
            'next' => 'We will let you know when the money has been returned. If bank details are needed, customer service will contact you through official Tuffero channels.',
        ],
        'cancellation_rejected' => [
            'subject' => 'Cancellation request for order :order was not approved',
            'status' => 'Cancellation request :ref was not approved. The order is not cancelled.',
            'next' => 'Contact customer service if you have questions about this decision.',
        ],
        'cancellation_refunded' => [
            'subject' => 'Money for order :order has been returned',
            'status' => 'The money for cancellation :ref has been returned.',
            'next' => 'When it arrives depends on your bank or payment method. Contact customer service if you have not received it.',
        ],
        'late_payment_refunded' => [
            'subject' => 'Money for order :order has been returned',
            'status' => 'Your payment for order :order arrived after the order was closed, and the money has been returned.',
            'next' => 'When it arrives depends on your bank or payment method. Contact customer service if you have not received it.',
        ],
        // D-282: laporan ke CS sebelum form refund/retur dibuka.
        'complaint_submitted' => [
            'subject' => 'Report :ref received',
            'status' => 'We have received report :ref for order :order, and it is waiting for customer service.',
            'next' => 'Contact customer service with the Talk to customer service button in the website chat and mention your order number for a faster reply. After customer service checks your report, we will let you know when the refund or return form is open.',
            'reference_label' => 'Report number',
            'button' => 'Open the report page',
            'path' => '/ajukan-refund',
        ],
        'complaint_opened' => [
            'subject' => 'The refund or return form for order :order is open',
            'status' => 'Customer service has opened your request. You can complete the refund or return form for order :order within 3 days.',
            'next' => 'Open the Request a Refund page, enter your order number and email or phone number, then complete the items, how you want it settled, and photo or video evidence within 3 days. The store admin decides after the evidence is checked.',
            'reference_label' => 'Report number',
            'button' => 'Complete the form',
            'path' => '/ajukan-refund',
        ],
        'complaint_closed' => [
            'subject' => 'Your report for order :order has been closed',
            'status' => 'Customer service closed your report for order :order without a refund or return request.',
            'next' => 'If the problem is not solved, complete the form on the Request a Refund page before the claim deadline.',
            'reference_label' => 'Report number',
            'button' => 'Open the report page',
            'path' => '/ajukan-refund',
        ],
        'refund_submitted' => [
            'subject' => 'Refund request :ref received',
            'status' => 'We have received refund request :ref for order :order.',
            'next' => 'If you have not uploaded your unboxing video in the form, send it to the Tuffero admin WhatsApp or email and mention your order number. Customer service will contact you.',
        ],
        'refund_approved' => [
            'subject' => 'Refund :ref approved',
            'status' => 'Refund request :ref for order :order was approved.',
            'next' => 'Customer service will contact you through official Tuffero channels to complete the refund.',
        ],
        'refund_return_label' => [
            'subject' => 'Return label :ref is ready to print',
            'status' => 'The return label for request :ref is ready to download.',
            'next' => 'Open Check Order, enter your order number and phone number, then download or print the return label and attach it to the parcel. The courier picks the parcel up at the order delivery address, so you do not need to take it to a courier office. The label is valid for 3 days; if the courier has not come by then, contact customer service for a new one. The refund or replacement is processed after we receive and check them.',
        ],
        // D-270: the goods must come back first. Used for refunds and returns, so the wording is neutral.
        'refund_send_back' => [
            'subject' => 'Request :ref approved, please send the items back',
            'status' => 'Request :ref for order :order was approved.',
            'next' => 'Send the items to the Tuffero warehouse in Malang within 7 days. Customer service will contact you with the address and how to send them. The refund or replacement is processed after we receive and check them.',
        ],
        'refund_send_reminder' => [
            'subject' => 'The deadline to send back :ref is close',
            'status' => 'We have not received the items for request :ref (order :order), and 2 days are left to send them.',
            'next' => 'Hand the items to the courier before the deadline. If the label is no longer valid or the courier has not come, contact customer service right away. If you have already sent them, ignore this message.',
        ],
        'refund_rejected' => [
            'subject' => 'Refund :ref was not approved',
            'status' => 'Refund request :ref for order :order was not approved.',
            'next' => 'Contact customer service if you have questions about this decision.',
        ],
        'refund_evidence_insufficient' => [
            'subject' => 'Unboxing video for refund :ref needs to be completed',
            'status' => 'The unboxing video for refund :ref is incomplete, so the request cannot move forward yet.',
            'next' => 'Send a clear video again to the Tuffero admin WhatsApp or email and mention your order number: starting from the tracking number, with the package still sealed, through to the product inside.',
        ],
        // D-251: return and exchange (resend, exchange, voucher) gives no money back, so it does not say refund.
        'return_submitted' => [
            'subject' => 'Return request :ref received',
            'status' => 'We have received return request :ref for order :order.',
            'next' => 'If you have not uploaded your unboxing video in the form, send it to the Tuffero admin WhatsApp or email and mention your order number. Customer service will contact you.',
        ],
        'return_approved' => [
            'subject' => 'Return :ref approved',
            'status' => 'Return request :ref for order :order was approved.',
            'next' => 'Customer service will contact you through official Tuffero channels to arrange the replacement or voucher.',
        ],
        'return_rejected' => [
            'subject' => 'Return :ref was not approved',
            'status' => 'Return request :ref for order :order was not approved.',
            'next' => 'Contact customer service if you have questions about this decision.',
        ],
        'return_evidence_insufficient' => [
            'subject' => 'Unboxing video for return :ref needs to be completed',
            'status' => 'The unboxing video for return :ref is incomplete, so the request cannot move forward yet.',
            'next' => 'Send a clear video again to the Tuffero admin WhatsApp or email and mention your order number: starting from the tracking number, with the package still sealed, through to the product inside.',
        ],
        'refund_paid_manual_transfer' => [
            'subject' => 'Refund :ref has been transferred',
            'status' => 'The money for refund :ref for order :order has been transferred.',
            'next' => 'When it arrives depends on your bank. Contact customer service if you have not received it.',
        ],
        'refund_paid_midtrans' => [
            'subject' => 'Refund :ref has been returned',
            'status' => 'Refund :ref for order :order has been returned to the payment method you used.',
            'next' => 'When it arrives depends on your bank or payment method. The estimate is on your order page. Contact customer service if you have not received it.',
        ],
        'refund_paid_resend' => [
            'subject' => 'Replacement for return :ref has been sent',
            'status' => 'Return :ref for order :order was settled by sending a replacement.',
            'next' => 'Contact customer service for delivery details of the replacement.',
        ],
        'refund_paid_voucher' => [
            'subject' => 'Replacement voucher for return :ref has been issued',
            'status' => 'Return :ref for order :order was settled with a replacement voucher.',
            'next' => 'Customer service will give you the voucher details. Contact them if you have not received it.',
        ],
    ],
];
