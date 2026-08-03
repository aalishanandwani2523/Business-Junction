const cart={};
const cartItems=document.getElementById("cartItems");
const subtotalElement=document.getElementById("subtotal");
const grandTotalElement=document.getElementById("grandTotal");
const cartJson=document.getElementById("cartJson");
const saleForm=document.getElementById("saleForm");
const paymentMethod=document.getElementById("paymentMethod");
const splitPaymentFields=document.getElementById("splitPaymentFields");
const cashAmount=document.getElementById("cashAmount");
const upiAmount=document.getElementById("upiAmount");
const otherAmount=document.getElementById("otherAmount");

const money=value=>`₹${Number(value).toFixed(2)}`;
const total=()=>Object.values(cart).reduce((sum,item)=>sum+item.price*item.quantity,0);

function renderCart(){
 const items=Object.values(cart),totalValue=total();
 cartItems.innerHTML=items.length?items.map(item=>`
 <div class="cart-item"><div><strong>${item.name}</strong><small>${money(item.price)} each</small></div>
 <div class="cart-controls"><button type="button" data-action="decrease" data-id="${item.id}">−</button><span>${item.quantity}</span><button type="button" data-action="increase" data-id="${item.id}">+</button></div>
 <strong>${money(item.price*item.quantity)}</strong></div>`).join(""):
 `<div class="empty-cart"><strong>Your cart is empty</strong><span>Select products from the menu to begin.</span></div>`;
 subtotalElement.textContent=money(totalValue);
 grandTotalElement.textContent=money(totalValue);
 cartJson.value=JSON.stringify(items);
}

function toggleSplit(){
 const split=paymentMethod.value==="split";
 splitPaymentFields.style.display=split?"grid":"none";
 if(split){cashAmount.value=total().toFixed(2);upiAmount.value="0.00";otherAmount.value="0.00";}
}

document.querySelectorAll(".product-card").forEach(button=>button.addEventListener("click",()=>{
 const id=button.dataset.productId;
 if(!cart[id])cart[id]={id:Number(id),name:button.dataset.productName,price:Number(button.dataset.productPrice),quantity:0};
 cart[id].quantity++;renderCart();
}));

cartItems.addEventListener("click",event=>{
 const button=event.target.closest("button[data-action]");
 if(!button)return;
 const id=button.dataset.id;
 if(button.dataset.action==="increase")cart[id].quantity++;
 else if(--cart[id].quantity<=0)delete cart[id];
 renderCart();
});

document.getElementById("clearCart").addEventListener("click",()=>{
 Object.keys(cart).forEach(id=>delete cart[id]);renderCart();
});

document.querySelectorAll(".category-tab").forEach(button=>button.addEventListener("click",()=>{
 document.querySelectorAll(".category-tab").forEach(tab=>tab.classList.remove("active"));
 button.classList.add("active");
 document.querySelectorAll(".product-card").forEach(product=>{
  product.style.display=button.dataset.category==="all"||product.dataset.category===button.dataset.category?"flex":"none";
 });
}));

paymentMethod.addEventListener("change",toggleSplit);

saleForm.addEventListener("submit",event=>{
 if(!Object.keys(cart).length){event.preventDefault();alert("Please add at least one product.");return;}
 if(paymentMethod.value==="split"){
  const splitTotal=Number(cashAmount.value||0)+Number(upiAmount.value||0)+Number(otherAmount.value||0);
  if(Math.abs(splitTotal-total())>0.01){event.preventDefault();alert(`Cash + UPI + Other must equal ${money(total())}`);}
 }
});

toggleSplit();
renderCart();