<?php
// File: invoice.php

declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

require_permission('sales.view');

$saleId = (int) (
    $_GET['id'] ?? 0
);

if ($saleId <= 0) {
    http_response_code(404);
    exit('Invoice not found.');
}

$isAdmin = is_admin_user();
$authorizedBranchId = 0;

if (!$isAdmin) {
    $authorizedBranchId = user_branch_id();

    if ($authorizedBranchId <= 0) {
        http_response_code(403);
        exit(
            'No valid branch is assigned to your account.'
        );
    }

    $branchCheck = db()->prepare(
        'SELECT id
         FROM branches
         WHERE id = ?
           AND is_active = 1
         LIMIT 1'
    );

    $branchCheck->execute([
        $authorizedBranchId,
    ]);

    if (!$branchCheck->fetch()) {
        http_response_code(403);
        exit(
            'Your assigned branch is inactive or unavailable.'
        );
    }
}

if ($isAdmin) {
    $saleQuery = db()->prepare(
        'SELECT
            s.*,
            b.name AS branch_name,
            b.address AS branch_address,
            b.phone AS branch_phone,
            u.full_name AS cashier_name,
            c.full_name AS customer_name,
            c.phone AS customer_phone
         FROM sales s
         INNER JOIN branches b
            ON b.id = s.branch_id
         INNER JOIN users u
            ON u.id = s.cashier_id
         LEFT JOIN customers c
            ON c.id = s.customer_id
         WHERE s.id = ?
         LIMIT 1'
    );

    $saleQuery->execute([
        $saleId,
    ]);
} else {
    $saleQuery = db()->prepare(
        'SELECT
            s.*,
            b.name AS branch_name,
            b.address AS branch_address,
            b.phone AS branch_phone,
            u.full_name AS cashier_name,
            c.full_name AS customer_name,
            c.phone AS customer_phone
         FROM sales s
         INNER JOIN branches b
            ON b.id = s.branch_id
         INNER JOIN users u
            ON u.id = s.cashier_id
         LEFT JOIN customers c
            ON c.id = s.customer_id
         WHERE s.id = ?
           AND s.branch_id = ?
         LIMIT 1'
    );

    $saleQuery->execute([
        $saleId,
        $authorizedBranchId,
    ]);
}

$sale = $saleQuery->fetch(
    PDO::FETCH_ASSOC
);

if (!$sale) {
    http_response_code(403);
    exit('Access denied.');
}

$itemQuery = db()->prepare(
    'SELECT
        product_name,
        quantity,
        unit_price,
        line_total
     FROM sale_items
     WHERE sale_id = ?
     ORDER BY id'
);

$itemQuery->execute([
    $saleId,
]);

$items = $itemQuery->fetchAll(
    PDO::FETCH_ASSOC
);

if (count($items) === 0) {
    http_response_code(404);
    exit('Invoice items not found.');
}

$paymentQuery = db()->prepare(
    'SELECT
        payment_method,
        amount
     FROM sale_payments
     WHERE sale_id = ?
     ORDER BY id'
);

$paymentQuery->execute([
    $saleId,
]);

$payments = $paymentQuery->fetchAll(
    PDO::FETCH_ASSOC
);

$grandTotal = round(
    (float) (
        $sale['grand_total'] ?? 0
    ),
    2
);

$paidAmount = 0.00;

foreach ($payments as $payment) {
    $paidAmount = round(
        $paidAmount
        + (float) (
            $payment['amount'] ?? 0
        ),
        2
    );
}

/*
 * A credit sale with no payment row is not paid.
 *
 * For non-credit legacy sales with no payment row,
 * use the sale total as paid for backwards compatibility.
 */
if (
    count($payments) === 0
    && strtolower(
        (string) (
            $sale['payment_method'] ?? ''
        )
    ) !== 'credit'
) {
    $paidAmount = $grandTotal;
}

$pending = round(
    max(
        0,
        $grandTotal - $paidAmount
    ),
    2
);

$paymentLabel = strtolower(
    (string) (
        $sale['payment_method'] ?? ''
    )
);

if (
    count($payments) >= 2
    && $paymentLabel === 'split'
) {
    $paymentLabel = 'split cash + upi';
}
?>
<!doctype html>
<html lang="en">

<head>

    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <title>
        Invoice <?= e(
            (string) $sale['invoice_number']
        ) ?>
    </title>

    <link
        rel="stylesheet"
        href="<?= e(
            url('assets/css/invoice.css')
        ) ?>"
    >

    <style>

        body {
            margin: 0;
            background: #eef5fb;
            font-family:
                Segoe UI,
                Arial,
                sans-serif;
        }

        .invoice-wrapper {
            max-width: 850px;
            margin: 40px auto;
            background: #fff;
            padding: 35px;
            box-shadow:
                0 10px 30px
                rgba(0, 0, 0, .08);
            border-radius: 15px;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            border-bottom: 2px dashed #ddd;
            padding-bottom: 20px;
        }

        .company h1 {
            margin: 0;
            color: #1674c8;
            font-size: 28px;
        }

        .company p {
            margin: 3px 0;
            color: #666;
        }

        .invoice-title {
            text-align: right;
        }

        .invoice-title h2 {
            margin: 0;
            font-size: 28px;
            color: #333;
        }

        .info {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 20px;
            margin: 25px 0;
        }

        .card {
            background: #f7fbff;
            padding: 15px;
            border-radius: 10px;
        }

        .card h4 {
            margin: 0 0 10px;
            color: #1674c8;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
        }

        table thead {
            background: #1674c8;
            color: #fff;
        }

        table th {
            padding: 12px;
        }

        table td {
            padding: 12px;
            border-bottom: 1px solid #eee;
        }

        table td:last-child,
        table th:last-child {
            text-align: right;
        }

        .total-box {
            margin-top: 30px;
            width: 320px;
            margin-left: auto;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            padding: 8px 0;
        }

        .grand {
            font-size: 22px;
            font-weight: bold;
            border-top: 2px solid #000;
            padding-top: 10px;
            margin-top: 10px;
        }

        .payment-box {
            margin-top: 30px;
            padding: 20px;
            background: #f8fcff;
            border-radius: 12px;
            border: 1px solid #d7ebff;
        }

        .payment-box h3 {
            margin-top: 0;
            color: #1674c8;
        }

        .payment-row {
            display: flex;
            justify-content: space-between;
            padding: 8px 0;
            border-bottom: 1px dashed #ddd;
        }

        .payment-row:last-child {
            border-bottom: 0;
        }

        .payment-method {
            font-weight: 600;
            text-transform: capitalize;
        }

        .footer {
            margin-top: 50px;
            text-align: center;
            color: #777;
            font-size: 13px;
        }

        .buttons {
            margin-bottom: 25px;
            display: flex;
            justify-content: space-between;
            gap: 10px;
        }

        .btn {
            padding: 10px 18px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            text-decoration: none;
            font-weight: bold;
        }

        .print {
            background: #1674c8;
            color: #fff;
        }

        .back {
            background: #ddd;
            color: #333;
        }

        .pending {
            color: #c53030;
            font-weight: bold;
        }

        .paid {
            color: #227548;
            font-weight: bold;
        }

        @media print {

            .buttons {
                display: none;
            }

            body {
                background: #fff;
            }

            .invoice-wrapper {
                box-shadow: none;
                margin: 0;
                max-width: 100%;
            }

        }

        @media (max-width: 700px) {

            .invoice-wrapper {
                margin: 0;
                padding: 20px;
                border-radius: 0;
            }

            .header {
                display: block;
            }

            .invoice-title {
                margin-top: 20px;
                text-align: left;
            }

            .info {
                grid-template-columns: 1fr;
            }

            .total-box {
                width: 100%;
            }

            .buttons {
                gap: 10px;
            }

            table {
                font-size: 13px;
            }

            table th,
            table td {
                padding: 8px 5px;
            }

        }

    </style>

</head>

<body>

<div class="invoice-wrapper">

    <div class="buttons">

        <a
            href="sales.php"
            class="btn back"
        >
            ← Back
        </a>

        <button
            onclick="window.print()"
            class="btn print"
            type="button"
        >
            Print Invoice
        </button>

    </div>

    <div class="header">

        <div class="company">

            <h1>
                Buba Junction
            </h1>

            <p>
                <?= e(
                    (string) (
                        $sale['branch_name']
                    )
                ) ?>
            </p>

            <?php if (
                !empty(
                    $sale['branch_address']
                )
            ): ?>

                <p>
                    <?= e(
                        (string) (
                            $sale[
                                'branch_address'
                            ]
                        )
                    ) ?>
                </p>

            <?php endif; ?>

            <?php if (
                !empty(
                    $sale['branch_phone']
                )
            ): ?>

                <p>
                    <?= e(
                        (string) (
                            $sale[
                                'branch_phone'
                            ]
                        )
                    ) ?>
                </p>

            <?php endif; ?>

        </div>

        <div class="invoice-title">

            <h2>
                TAX INVOICE
            </h2>

            <strong>
                <?= e(
                    (string) (
                        $sale[
                            'invoice_number'
                        ]
                    )
                ) ?>
            </strong>

        </div>

    </div>

    <div class="info">

        <div class="card">

            <h4>
                Customer
            </h4>

            <strong>
                <?= e(
                    $sale['customer_name']
                    ?: 'Walk-in Customer'
                ) ?>
            </strong>

            <?php if (
                !empty(
                    $sale['customer_phone']
                )
            ): ?>

                <br>

                <?= e(
                    (string) (
                        $sale[
                            'customer_phone'
                        ]
                    )
                ) ?>

            <?php endif; ?>

        </div>

        <div class="card">

            <h4>
                Sale Details
            </h4>

            Invoice:
            <?= e(
                (string) (
                    $sale[
                        'invoice_number'
                    ]
                )
            ) ?>

            <br>

            Date:
            <?= e(
                date(
                    'd M Y h:i A',
                    strtotime(
                        (string) (
                            $sale[
                                'sale_date'
                            ]
                        )
                    )
                )
            ) ?>

            <br>

            Cashier:
            <?= e(
                (string) (
                    $sale[
                        'cashier_name'
                    ]
                )
            ) ?>

        </div>

    </div>

    <table>

        <thead>

            <tr>

                <th>
                    Product
                </th>

                <th>
                    Qty
                </th>

                <th>
                    Rate
                </th>

                <th>
                    Total
                </th>

            </tr>

        </thead>

        <tbody>

            <?php foreach (
                $items as $item
            ): ?>

                <tr>

                    <td>
                        <?= e(
                            (string) (
                                $item[
                                    'product_name'
                                ]
                            )
                        ) ?>
                    </td>

                    <td>
                        <?= e(
                            (string) (
                                $item[
                                    'quantity'
                                ]
                            )
                        ) ?>
                    </td>

                    <td>
                        ₹<?= number_format(
                            (float) (
                                $item[
                                    'unit_price'
                                ]
                            ),
                            0
                        ) ?>
                    </td>

                    <td>
                        ₹<?= number_format(
                            (float) (
                                $item[
                                    'line_total'
                                ]
                            ),
                            0
                        ) ?>
                    </td>

                </tr>

            <?php endforeach; ?>

        </tbody>

    </table>

    <div class="payment-box">

        <h3>
            Payment Details
        </h3>

        <?php if (
            count($payments) > 0
        ): ?>

            <?php foreach (
                $payments as $payment
            ): ?>

                <div class="payment-row">

                    <span class="payment-method">

                        <?= e(
                            ucfirst(
                                (string) (
                                    $payment[
                                        'payment_method'
                                    ]
                                )
                            )
                        ) ?>

                    </span>

                    <strong>
                        ₹<?= number_format(
                            (float) (
                                $payment[
                                    'amount'
                                ]
                            ),
                            0
                        ) ?>
                    </strong>

                </div>

            <?php endforeach; ?>

        <?php else: ?>

            <div class="payment-row">

                <span class="payment-method">

                    <?= e(
                        ucfirst(
                            $paymentLabel
                        )
                    ) ?>

                </span>

                <strong>
                    ₹<?= number_format(
                        $grandTotal,
                        0
                    ) ?>
                </strong>

            </div>

        <?php endif; ?>

    </div>

    <div class="total-box">

        <div class="total-row">

            <span>
                Subtotal
            </span>

            <strong>
                ₹<?= number_format(
                    (float) (
                        $sale[
                            'subtotal'
                        ]
                    ),
                    0
                ) ?>
            </strong>

        </div>

        <div class="total-row">

            <span>
                Discount
            </span>

            <strong>
                -₹<?= number_format(
                    (float) (
                        $sale[
                            'discount_amount'
                        ]
                    ),
                    0
                ) ?>
            </strong>

        </div>

        <?php if (
            (float) (
                $sale[
                    'tax_amount'
                ] ?? 0
            ) > 0
        ): ?>

            <div class="total-row">

                <span>
                    Tax
                </span>

                <strong>
                    ₹<?= number_format(
                        (float) (
                            $sale[
                                'tax_amount'
                            ]
                        ),
                        0
                    ) ?>
                </strong>

            </div>

        <?php endif; ?>

        <div class="total-row grand">

            <span>
                Total
            </span>

            <strong>
                ₹<?= number_format(
                    $grandTotal,
                    0
                ) ?>
            </strong>

        </div>

        <div class="total-row">

            <span>
                Paid
            </span>

            <strong
                class="<?= $pending > 0
                    ? 'pending'
                    : 'paid' ?>"
            >
                ₹<?= number_format(
                    $paidAmount,
                    0
                ) ?>
            </strong>

        </div>

        <?php if (
            $pending > 0
        ): ?>

            <div
                class="total-row pending"
            >

                <span>
                    Pending
                </span>

                <strong>
                    ₹<?= number_format(
                        $pending,
                        0
                    ) ?>
                </strong>

            </div>

        <?php endif; ?>

    </div>

    <div class="footer">

        <h3>
            Thank You for Visiting ❤️
        </h3>

        <p>
            Buba Junction
        </p>

        <p>
            Please Visit Again
        </p>

        <br>

        <small>
            Powered by BusinessOS
        </small>

    </div>

</div>

</body>

</html>