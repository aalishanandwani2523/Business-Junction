// File: assets/js/pos.js

'use strict';

const cart = {};

const cartItems = document.getElementById('cartItems');
const subtotalElement = document.getElementById('subtotal');
const grandTotalElement = document.getElementById('grandTotal');
const cartJson = document.getElementById('cartJson');
const saleForm = document.getElementById('saleForm');
const paymentMethod = document.getElementById('paymentMethod');
const splitPayment = document.getElementById('splitPayment');
const cashAmount = document.getElementById('cashAmount');
const upiAmount = document.getElementById('upiAmount');
const splitReceived = document.getElementById('splitReceived');

function safeNumber(value) {
    const number = Number(value);

    return Number.isFinite(number)
        ? number
        : 0;
}

function roundMoney(value) {
    return Math.round(
        safeNumber(value) * 100
    ) / 100;
}

function wholeMoney(value) {
    return Math.round(
        safeNumber(value)
    );
}

function money(value) {
    return `₹${wholeMoney(value)}`;
}

function total() {
    return roundMoney(
        Object.values(cart).reduce(
            (sum, item) => {
                return (
                    sum
                    + safeNumber(item.price)
                    * safeNumber(item.quantity)
                );
            },
            0
        )
    );
}

function renderCart() {
    const items =
        Object.values(cart);

    const subtotal =
        total();

    if (!cartItems) {
        return;
    }

    if (items.length === 0) {
        cartItems.innerHTML = `
            <div class="empty-cart">
                <strong>
                    Your cart is empty
                </strong>

                <span>
                    Select products from the menu to begin.
                </span>
            </div>
        `;
    } else {
        cartItems.innerHTML =
            items.map((item) => {
                const lineTotal =
                    roundMoney(
                        safeNumber(item.price)
                        * safeNumber(item.quantity)
                    );

                return `
                    <div class="cart-item">

                        <div>
                            <strong>
                                ${escapeHtml(
                                    item.name
                                )}
                            </strong>

                            <small>
                                ${money(item.price)} each
                            </small>
                        </div>

                        <div class="cart-controls">

                            <button
                                type="button"
                                data-action="decrease"
                                data-id="${item.id}"
                                aria-label="Decrease quantity"
                            >
                                −
                            </button>

                            <span>
                                ${item.quantity}
                            </span>

                            <button
                                type="button"
                                data-action="increase"
                                data-id="${item.id}"
                                aria-label="Increase quantity"
                            >
                                +
                            </button>

                        </div>

                        <strong>
                            ${money(lineTotal)}
                        </strong>

                    </div>
                `;
            }).join('');
    }

    if (subtotalElement) {
        subtotalElement.textContent =
            money(subtotal);
    }

    if (grandTotalElement) {
        grandTotalElement.textContent =
            money(subtotal);
    }

    if (cartJson) {
        cartJson.value =
            JSON.stringify(items);
    }

    if (
        paymentMethod
        && paymentMethod.value === 'split'
    ) {
        calculateUpiFromCash();
    }
}

function updateSplitPayment() {
    if (
        !cashAmount
        || !upiAmount
        || !splitReceived
    ) {
        return;
    }

    const totalValue =
        wholeMoney(total());

    let cash =
        wholeMoney(
            cashAmount.value
        );

    let upi =
        wholeMoney(
            upiAmount.value
        );

    if (cash < 0) {
        cash = 0;
    }

    if (upi < 0) {
        upi = 0;
    }

    const received =
        cash + upi;

    splitReceived.textContent =
        money(received);

    const remaining =
        totalValue - received;

    const remainingElement =
        document.getElementById(
            'splitRemaining'
        );

    if (remainingElement) {
        remainingElement.textContent =
            money(
                Math.max(
                    0,
                    remaining
                )
            );
    }
}

function calculateUpiFromCash() {
    if (
        !cashAmount
        || !upiAmount
    ) {
        return;
    }

    const totalValue =
        wholeMoney(total());

    let cash =
        wholeMoney(
            cashAmount.value
        );

    if (cash < 0) {
        cash = 0;
    }

    if (cash > totalValue) {
        cash = totalValue;
    }

    const upi =
        Math.max(
            0,
            totalValue - cash
        );

    cashAmount.value =
        String(cash);

    upiAmount.value =
        String(upi);

    updateSplitPayment();
}

function toggleSplitPayment() {
    if (
        !paymentMethod
        || !splitPayment
    ) {
        return;
    }

    const isSplit =
        paymentMethod.value === 'split';

    splitPayment.hidden =
        !isSplit;

    if (!isSplit) {
        return;
    }

    calculateUpiFromCash();
}

function addProduct(button) {
    const id =
        button.dataset.productId;

    if (!id) {
        return;
    }

    const name =
        button.dataset.productName
        || 'Product';

    const price =
        safeNumber(
            button.dataset.productPrice
        );

    if (!cart[id]) {
        cart[id] = {
            id: Number(id),
            name: name,
            price: price,
            quantity: 1
        };
    } else {
        cart[id].quantity += 1;
    }

    renderCart();
}

function changeQuantity(id, delta) {
    if (!cart[id]) {
        return;
    }

    const newQuantity =
        cart[id].quantity + delta;

    if (newQuantity <= 0) {
        delete cart[id];
    } else {
        cart[id].quantity =
            newQuantity;
    }

    renderCart();
}

function clearCart() {
    Object.keys(cart).forEach(
        (id) => {
            delete cart[id];
        }
    );

    renderCart();

    if (cashAmount) {
        cashAmount.value = '0';
    }

    if (upiAmount) {
        upiAmount.value = '0';
    }

    updateSplitPayment();
}

function activateCategory(button) {
    document
        .querySelectorAll('.category-tab')
        .forEach((tab) => {
            tab.classList.remove(
                'active'
            );
        });

    button.classList.add(
        'active'
    );

    const category =
        button.dataset.category;

    document
        .querySelectorAll('.product-card')
        .forEach((product) => {
            const productCategory =
                product.dataset.category;

            const shouldShow =
                category === 'all'
                || productCategory === category;

            product.style.display =
                shouldShow
                    ? 'flex'
                    : 'none';
        });
}

function escapeHtml(value) {
    const element =
        document.createElement('div');

    element.textContent =
        String(value ?? '');

    return element.innerHTML;
}

function validateSale() {
    if (
        Object.keys(cart).length === 0
    ) {
        alert(
            'Please add at least one product.'
        );

        return false;
    }

    if (
        paymentMethod
        && paymentMethod.value === 'split'
    ) {
        const totalValue =
            wholeMoney(total());

        const cash =
            wholeMoney(
                cashAmount?.value
            );

        const upi =
            wholeMoney(
                upiAmount?.value
            );

        const splitTotal =
            cash + upi;

        if (
            cash <= 0
            || upi <= 0
        ) {
            alert(
                'Please enter both Cash and UPI amounts.'
            );

            return false;
        }

        if (
            splitTotal !== totalValue
        ) {
            alert(
                'Cash + UPI must equal the final bill total.'
            );

            return false;
        }
    }

    return true;
}

document
    .querySelectorAll('.product-card')
    .forEach((button) => {
        button.addEventListener(
            'click',
            () => {
                addProduct(button);
            }
        );
    });

cartItems?.addEventListener(
    'click',
    (event) => {
        const button =
            event.target.closest(
                'button[data-action]'
            );

        if (!button) {
            return;
        }

        const id =
            button.dataset.id;

        const action =
            button.dataset.action;

        if (action === 'increase') {
            changeQuantity(id, 1);
        }

        if (action === 'decrease') {
            changeQuantity(id, -1);
        }
    }
);

document
    .getElementById('clearCart')
    ?.addEventListener(
        'click',
        clearCart
    );

document
    .querySelectorAll('.category-tab')
    .forEach((button) => {
        button.addEventListener(
            'click',
            () => {
                activateCategory(button);
            }
        );
    });

paymentMethod?.addEventListener(
    'change',
    () => {
        toggleSplitPayment();
    }
);

cashAmount?.addEventListener(
    'input',
    () => {
        if (
            paymentMethod
            && paymentMethod.value === 'split'
        ) {
            calculateUpiFromCash();
        }
    }
);

upiAmount?.addEventListener(
    'input',
    () => {
        if (
            paymentMethod
            && paymentMethod.value === 'split'
        ) {
            upiAmount.value =
                String(
                    wholeMoney(
                        upiAmount.value
                    )
                );

            updateSplitPayment();
        }
    }
);

saleForm?.addEventListener(
    'submit',
    (event) => {
        if (!validateSale()) {
            event.preventDefault();

            return;
        }

        if (cashAmount) {
            cashAmount.value =
                String(
                    wholeMoney(
                        cashAmount.value
                    )
                );
        }

        if (upiAmount) {
            upiAmount.value =
                String(
                    wholeMoney(
                        upiAmount.value
                    )
                );
        }
    }
);

toggleSplitPayment();
renderCart();