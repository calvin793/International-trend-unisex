const state = { user: null, csrf: '', shopCsrf: '', catalog: null, branding: { system_name: 'International Trend Unisex', system_logo_path: '/assets/shop-symbol.png' }, page: 'dashboard', products: [], cart: [], branch: '', posBranch: '', shop: { branch: '', products: [], cart: [], customer: null } };
const app = document.querySelector('#app');
const toastEl = document.querySelector('#toast');
const apiCache = new Map();
const apiRequests = new Map();
const apiCacheTtl = 15000;
let apiRevision = 0;
let deferredInstallPrompt = null;

window.addEventListener('beforeinstallprompt', event => {
  event.preventDefault();
  deferredInstallPrompt = event;
  document.querySelectorAll('[data-install-app]').forEach(control => { control.hidden = false; });
});

window.addEventListener('appinstalled', () => {
  deferredInstallPrompt = null;
  document.querySelectorAll('[data-install-app]').forEach(control => { control.hidden = true; });
  toast('International Trend Unisex was installed.');
});

if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js')
    .catch(error => console.warn('App service worker registration failed:', error)));
}

const money = value => new Intl.NumberFormat('en-TZ', { maximumFractionDigits: 0 }).format(Number(value || 0)) + ' TZS';
const financeMoney = value => new Intl.NumberFormat('en-TZ', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value || 0)) + ' TZS';
const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
const dateTime = value => value ? new Date(String(value).replace(' ', 'T')).toLocaleString('en-TZ', { dateStyle: 'medium', timeStyle: 'short' }) : '—';
const storeDate = () => {
  const parts = Object.fromEntries(new Intl.DateTimeFormat('en', { timeZone: 'Africa/Dar_es_Salaam', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date()).map(part => [part.type, part.value]));
  return `${parts.year}-${parts.month}-${parts.day}`;
};

function downloadCsv(filename, rows) {
  const csv = rows.map(row => row.map(value => `"${String(value ?? '').replaceAll('"', '""')}"`).join(',')).join('\r\n');
  const url = URL.createObjectURL(new Blob(['\uFEFF', csv], { type: 'text/csv;charset=utf-8' }));
  const link = document.createElement('a'); link.href = url; link.download = filename; link.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function toast(message, error = false) {
  toastEl.textContent = message;
  toastEl.className = `toast show${error ? ' error' : ''}`;
  clearTimeout(toastEl.timer);
  toastEl.timer = setTimeout(() => toastEl.className = 'toast', 3500);
}

async function refreshNotificationBell() {
  const bell = document.querySelector('[data-action="notifications"]');
  if (!bell || !state.user) return;
  try {
    const result = await api('/api/notifications');
    const unread = result.notifications.filter(item => !item.read_at).length;
    bell.classList.toggle('has-unread', unread > 0);
    const badge = bell.querySelector('.notification-badge');
    if (badge) { badge.textContent = unread > 99 ? '99+' : String(unread); badge.hidden = unread === 0; }
  } catch (error) { console.warn('Notification count failed:', error); }
}

async function api(path, options = {}) {
  const method = options.method || 'GET';
  const shopCsrf = options.shopCsrf === true;
  const fetchOptions = { ...options };
  delete fetchOptions.shopCsrf;
  const cacheable = method === 'GET' && /^\/api\/(catalog|dashboard|products|sales|staff|branches|stock\/movements|settings|finance\/summary|expenses|shop\/branches|shop\/products)(\?|$)/.test(path);
  if (cacheable) {
    const cached = apiCache.get(path);
    if (cached && cached.expiresAt > Date.now()) return cached.value;
    if (apiRequests.has(path)) return apiRequests.get(path);
  }
  const isForm = options.body instanceof FormData;
  const headers = { 'Accept': 'application/json', ...(options.body && !isForm ? { 'Content-Type': 'application/json' } : {}), ...(options.method && options.method !== 'GET' ? { [shopCsrf ? 'X-Shop-CSRF-Token' : 'X-CSRF-Token']: shopCsrf ? state.shopCsrf : state.csrf } : {}), ...options.headers };
  const revision = apiRevision;
  const request = (async () => {
    try {
      const response = await fetch(path, { ...fetchOptions, headers, body: options.body ? (isForm ? options.body : JSON.stringify(options.body)) : undefined });
      const result = await response.json().catch(() => ({}));
      if (!response.ok) {
        if (response.status === 401 && state.user) {
          state.user = null;
          renderLogin();
        }
        throw new Error(result.error || `The request failed (${response.status}).`);
      }
      if (cacheable && revision === apiRevision) {
        apiCache.set(path, { value: result, expiresAt: Date.now() + apiCacheTtl });
      } else if (method !== 'GET') {
        apiRevision++;
        apiCache.clear();
        apiRequests.clear();
      }
      return result;
    } finally {
      if (cacheable && apiRequests.get(path) === request) apiRequests.delete(path);
    }
  })();
  if (cacheable) apiRequests.set(path, request);
  return request;
}

function button(text, action, kind = 'secondary', attrs = '') {
  return `<button type="button" class="btn ${kind}" data-action="${action}" ${attrs}>${text}</button>`;
}

function installButton() {
  return `<button type="button" class="btn secondary small" data-action="install-app" ${deferredInstallPrompt ? '' : 'hidden'}>Install app</button>`;
}

function avatarMarkup(user, className) {
  return user.profile_picture_path
    ? `<img class="${className} avatar-image" src="${esc(user.profile_picture_path)}" alt="${esc(user.full_name)}">`
    : `<div class="${className}">${esc(user.full_name.slice(0, 1).toUpperCase())}</div>`;
}

function notificationWarning(notifications) {
  if (!notifications) return '';
  const issues = [];
  if (notifications.receipt_email_sent === false) {
    issues.push(notifications.receipt_email_queued ? 'receipt email queued for automatic retry' : 'receipt email failed');
  }
  if (notifications.low_stock_email_queued === false) issues.push('low-stock email could not be queued');
  if (notifications.stock_added_email_queued === false) issues.push('restock email could not be queued');
  return issues.length ? ` · ${issues.join('; ')}. Ask the manager to check email settings.` : '';
}

function renderLogin(setup = false) {
  const resetToken = new URLSearchParams(location.search).get('reset_token');
  if (!setup && resetToken) { renderPasswordReset(resetToken); return; }
  app.innerHTML = `<main class="auth-page"><section class="auth-card">
    <img class="auth-logo" src="${esc(state.branding.system_logo_path)}" alt="${esc(state.branding.system_name)}">
    <p class="eyebrow">${setup ? 'GET STARTED' : 'WELCOME BACK'}</p>
    <h1>${setup ? 'Create your manager account' : 'Sign in to your account'}</h1>
    <p class="muted">${setup ? 'This account will have full access to manage your store.' : 'Sign in with the username and password provided by your manager.'}</p>
    <form id="auth-form" class="form-stack">
      ${setup ? '<label>Full name<input name="full_name" required autocomplete="name" maxlength="160" placeholder="Manager name"></label>' : ''}
      <label>Username<input name="username" required autocomplete="username" maxlength="60" placeholder="e.g. manager"></label>
      <label>Password<input name="password" type="password" required autocomplete="${setup ? 'new-password' : 'current-password'}" ${setup ? 'minlength="10"' : ''} placeholder="${setup ? 'At least 10 characters' : 'Enter your password'}"></label>
      <button class="btn primary full" type="submit">${setup ? 'Create account' : 'Sign in'}</button>
    </form>
    ${!setup ? '<button class="text-btn auth-forgot" type="button" data-action="forgot-password">Forgot password?</button>' : ''}
    <div class="auth-shop-link"><span>Looking to buy from us?</span><button class="btn secondary full" type="button" data-action="open-shop">Shop with International Trend Unisex</button>${installButton()}</div>
    <p class="auth-foot">${esc(state.branding.system_name)} store management system</p>
  </section></main>`;
  document.querySelector('#auth-form').addEventListener('submit', async event => {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    try {
      const result = await api(setup ? '/api/setup' : '/api/login', { method: 'POST', body: form });
      state.user = result.user;
      state.csrf = result.csrf_token || state.csrf;
      await initialize();
    } catch (error) { toast(error.message, true); }
  });
}

function renderPasswordReset(token) {
  app.innerHTML = `<main class="auth-page"><section class="auth-card"><img class="auth-logo" src="/assets/shop-logo.png" alt="International Trend Unisex"><p class="eyebrow">ACCOUNT SECURITY</p><h1>Reset password</h1><p class="muted">Choose a new password for your account.</p><form id="reset-form" class="form-stack"><label>New password<input name="new_password" type="password" minlength="10" required></label><label>Confirm password<input name="confirm_password" type="password" minlength="10" required></label><button class="btn primary full">Reset password</button></form></section></main>`;
  document.querySelector('#reset-form').onsubmit = async event => { event.preventDefault(); const form = Object.fromEntries(new FormData(event.currentTarget)); if (form.new_password !== form.confirm_password) { toast('The passwords do not match.', true); return; } try { await api('/api/password-reset', { method: 'POST', body: { token, new_password: form.new_password } }); history.replaceState({}, '', '/'); toast('Password reset successfully. Please sign in.'); renderLogin(false); } catch (error) { toast(error.message, true); } };
}

function forgotPasswordDialog() {
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">ACCOUNT SECURITY</p><h2>Forgot password?</h2></div><button class="close-btn" data-action="close-modal">×</button></div><form id="forgot-form" class="form-stack"><p class="muted">Enter the email attached to your staff account.</p><label>Email<input name="email" type="email" required></label><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">Send reset link</button></div></form>`);
  root.querySelector('#forgot-form').onsubmit = async event => { event.preventDefault(); try { const form = Object.fromEntries(new FormData(event.currentTarget)); await api('/api/password-reset-request', { method: 'POST', body: form }); root.remove(); toast('If the email exists, a reset link has been sent.'); } catch (error) { toast(error.message, true); } };
}

async function renderShop() {
  try {
    const [bootstrap, me] = await Promise.all([
      api('/api/shop/bootstrap'),
      api('/api/customer/me'),
    ]);
    state.shopCsrf = bootstrap.csrf_token;
    state.shop.branding = bootstrap.branding || { name: 'International Trend Unisex', logo_path: '/assets/shop-logo.png' };
    state.shop.branches = bootstrap.branches;
    state.shop.customer = me.customer;
    if (!state.shop.branches.some(branch => String(branch.id) === String(state.shop.branch))) {
      state.shop.branch = String(state.shop.branches[0]?.id || '');
      state.shop.cart = [];
    }
    state.shop.products = state.shop.branch
      ? (await api(`/api/shop/products?branch_id=${encodeURIComponent(state.shop.branch)}`)).products
      : [];
    renderShopPage();
  } catch (error) {
    app.innerHTML = `<main class="auth-page"><section class="auth-card"><img class="auth-logo" src="/assets/shop-logo.png" alt="International Trend Unisex"><h1>Shop is unavailable</h1><p class="muted">${esc(error.message)}</p><button class="btn secondary full" data-action="shop-back">Back to staff sign in</button></section></main>`;
  }
}

function renderShopPage() {
  const shop = state.shop;
  const selectedBranch = shop.branches.find(branch => String(branch.id) === String(shop.branch));
  const products = shop.products || [];
  const cartTotal = shop.cart.reduce((sum, item) => sum + Number(item.selling_price) * item.quantity, 0);
  const cartCount = shop.cart.reduce((sum, item) => sum + item.quantity, 0);
  const branchOptions = shop.branches.map(branch => `<option value="${branch.id}" ${String(branch.id) === String(shop.branch) ? 'selected' : ''}>${esc(branch.name)}</option>`).join('');
  const categories = [...new Set(products.map(product => product.category).filter(Boolean))];
  const productCards = products.length ? products.map(shopProductCard).join('') : '<div class="empty-state shop-empty"><span>◇</span><strong>No products available at this branch</strong><p>Please check back later or select another branch.</p></div>';
  const accountForm = shop.customer ? `<div class="shop-account-box"><div><strong>${esc(shop.customer.full_name)}</strong><small>@${esc(shop.customer.username)} · WhatsApp ${esc(shop.customer.phone)}</small></div><button class="btn secondary small" data-action="shop-logout">Sign out</button></div>` :
    `<section class="shop-account-box shop-account-form"><div><strong>${shop.accountMode === 'register' ? 'Create a customer account' : 'Customer sign in'}</strong><small>${shop.accountMode === 'register' ? 'Your account keeps your contact details and order history.' : 'Sign in to place your order.'}</small></div>
      <form id="shop-account-form" class="form-stack">
        ${shop.accountMode === 'register' ? '<label>Full name<input name="full_name" required maxlength="160" autocomplete="name"></label>' : ''}
        <label>Username<input name="username" required maxlength="60" autocomplete="username"></label>
        ${shop.accountMode === 'register' ? '<label>WhatsApp number<input name="phone" type="tel" required maxlength="24" autocomplete="tel" placeholder="+255712345678"><small>Use your country code; a working WhatsApp number helps the manager contact you about the order.</small></label>' : ''}
        <label>Password<input name="password" type="password" required minlength="${shop.accountMode === 'register' ? '10' : '1'}" maxlength="200" autocomplete="${shop.accountMode === 'register' ? 'new-password' : 'current-password'}"></label>
        <button class="btn primary full" type="submit">${shop.accountMode === 'register' ? 'Create account' : 'Sign in'}</button>
      </form>
      <button class="text-btn shop-account-toggle" data-action="shop-toggle-account">${shop.accountMode === 'register' ? 'Already have an account? Sign in' : 'New customer? Create an account'}</button>
    </section>`;
  const orders = shop.customer ? `<section class="section-card shop-orders"><div class="section-head"><div><h2>My orders</h2><p>Pending orders reserve stock for up to 24 hours.</p></div><button class="text-btn" data-action="shop-refresh-orders">Refresh</button></div><div id="shop-orders-content"><div class="loading-block">Loading your orders...</div></div></section>` : '';
  app.innerHTML = `<main class="shop-page">
    <header class="shop-header"><a class="shop-brand" href="#" data-action="shop-back"><img src="/assets/shop-logo.png" alt="International Trend Unisex"></a><div class="shop-header-actions">${shop.customer ? `<span class="shop-welcome">Hello, ${esc(shop.customer.full_name.split(' ')[0])}</span>` : ''}${installButton()}<button class="btn secondary small" data-action="shop-back">Staff / manager sign in</button></div></header>
    <section class="shop-hero"><div><p class="eyebrow">INTERNATIONAL TREND UNISEX</p><h1>Find your next favourite.</h1><p>Shop available items at your preferred branch and send your order directly to our team.</p></div><div class="shop-branch-select"><label for="shop-branch">Choose branch</label><select id="shop-branch">${branchOptions || '<option value="">No active branches</option>'}</select>${selectedBranch ? `<small>Showing stock available at ${esc(selectedBranch.name)} only.</small>` : ''}</div></section>
    <div class="shop-layout"><section class="shop-catalog"><div class="shop-catalog-head"><div><h2>Available products</h2><p>${products.length} styles${categories.length ? ` · ${categories.map(esc).join(' · ')}` : ''}</p></div><label class="shop-search"><span>⌕</span><input id="shop-search" type="search" placeholder="Search products..."></label></div><div class="shop-product-grid" id="shop-product-grid">${productCards}</div></section>
      <aside class="shop-sidebar"><section class="shop-cart-card"><div class="shop-cart-heading"><div><h2>Your cart</h2><p>${cartCount} ${cartCount === 1 ? 'item' : 'items'}</p></div><button class="text-btn" data-action="shop-clear-cart">Clear</button></div>
        <div class="shop-cart-items">${shop.cart.length ? shop.cart.map(item => `<div class="shop-cart-row"><div><strong>${esc(item.name)}</strong><small>${esc(item.color || '')} · ${esc(item.size || '')} · ${money(item.selling_price)} each</small></div><div class="shop-quantity"><button data-action="shop-qty-minus" data-id="${esc(item.selection_key)}" aria-label="Remove one">−</button><span>${item.quantity}</span><button data-action="shop-qty-plus" data-id="${esc(item.selection_key)}" aria-label="Add one">+</button></div><strong>${money(Number(item.selling_price) * item.quantity)}</strong></div>`).join('') : '<div class="shop-cart-empty">Your cart is empty. Choose an item to get started.</div>'}</div>
        <div class="shop-cart-total"><span>Estimated total</span><strong>${money(cartTotal)}</strong></div>
        <button class="btn primary full" data-action="shop-checkout" ${!cartCount || !shop.customer ? 'disabled' : ''}>Place order <span>→</span></button>
        <p class="shop-reservation-note">Your order reserves the selected stock for 24 hours. Payment is confirmed with the manager.</p>
        ${!shop.customer && cartCount ? '<p class="shop-signin-hint">Sign in or create a customer account below to place your order.</p>' : ''}
      </section>${accountForm}</aside>
    </div>${orders}
    <footer class="shop-footer">A manager will contact you on WhatsApp to confirm your order. Please do not send payment before it is confirmed.</footer>
  </main>`;
  const shopBrandImage = app.querySelector('.shop-brand img');
  if (shopBrandImage && shop.branding) { shopBrandImage.src = shop.branding.logo_path; shopBrandImage.alt = shop.branding.name; }
  if (shop.branding) { app.querySelector('.shop-hero .eyebrow')?.replaceChildren(document.createTextNode(shop.branding.name.toUpperCase())); app.querySelector('.shop-footer')?.replaceChildren(document.createTextNode(`A manager from ${shop.branding.name} will contact you on WhatsApp to confirm your order. Please do not send payment before it is confirmed.`)); }

  app.querySelector('#shop-branch').onchange = async event => {
    state.shop.branch = event.target.value;
    state.shop.cart = [];
    await renderShop();
  };
  const productGrid = app.querySelector('#shop-product-grid');
  productGrid.addEventListener('change', event => {
    const select = event.target.closest('[data-shop-color], [data-shop-size]');
    if (!select) return;
    const product = products.find(item => Number(item.product_id) === Number(select.dataset.productId));
    const card = select.closest('.shop-product-card');
    if (product && card) updateShopProductSelection(card, product, select.hasAttribute('data-shop-color'));
  });
  app.querySelector('#shop-search').oninput = event => {
    const query = event.target.value.trim().toLowerCase();
    const filtered = products.filter(product => [product.name, product.category, ...product.variants.flatMap(variant => [variant.color, variant.size])].join(' ').toLowerCase().includes(query));
    app.querySelector('#shop-product-grid').innerHTML = filtered.length ? filtered.map(shopProductCard).join('') : '<div class="empty-state shop-empty"><strong>No matching products</strong></div>';
  };
  app.querySelector('#shop-account-form')?.addEventListener('submit', async event => {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    const register = state.shop.accountMode === 'register';
    try {
      const result = await api(register ? '/api/customer/register' : '/api/customer/login', { method: 'POST', body: form, shopCsrf: true });
      state.shop.customer = result.customer;
      state.shopCsrf = result.csrf_token;
      toast(register ? 'Customer account created.' : 'Signed in successfully.');
      await renderShop();
    } catch (error) { toast(error.message, true); }
  });
  if (shop.customer) loadCustomerOrders();
}

function shopProductCard(product) {
  const colors = [...new Map(product.variants.map(variant => [String(variant.color_id), variant])).values()];
  const initialColor = colors[0];
  const initialVariant = product.variants.find(variant => String(variant.color_id) === String(initialColor?.color_id)) || product.variants[0];
  const image = product.image_paths?.[0] || product.image_path;
  const photoButton = image
    ? `<button type="button" class="shop-product-photo" data-action="shop-images" data-id="${product.product_id}" aria-label="Preview all photos of ${esc(product.name)}"><img class="shop-product-image" src="${esc(image)}" alt="${esc(product.name)}"><span>View ${product.image_paths?.length || 1} photos</span></button>`
    : '<div class="shop-product-placeholder">ITU</div>';
  const colorOptions = colors.map(color => `<option value="${esc(color.color_id ?? 'null')}">${esc(color.color || 'Any color')}</option>`).join('');
  const availableSizes = product.variants.filter(variant => String(variant.color_id) === String(initialVariant?.color_id));
  const sizeOptions = availableSizes.map(variant => `<option value="${esc(variant.size_id ?? 'null')}">${esc(variant.size || 'One size')}</option>`).join('');
  const hasSizeChoices = colors.some(color =>
    product.variants.filter(variant => String(variant.color_id) === String(color.color_id)).length > 1
  );
  const colorControl = colors.length > 1
    ? `<label class="shop-option-label"><span>Color</span><select data-shop-color data-product-id="${product.product_id}">${colorOptions}</select></label>`
    : `<div class="shop-option-value"><span>Color</span><strong data-shop-color-static data-color-id="${esc(initialVariant?.color_id ?? 'null')}">${esc(initialVariant?.color || 'Any color')}</strong></div>`;
  const sizeControl = hasSizeChoices
    ? `<label class="shop-option-label"><span>Size</span><select data-shop-size data-product-id="${product.product_id}">${sizeOptions}</select></label>`
    : `<div class="shop-option-value" data-shop-size-static data-size-id="${esc(initialVariant?.size_id ?? 'null')}"><span>Size</span><strong>${esc(initialVariant?.size || 'One size')}</strong></div>`;
  return `<article class="shop-product-card">
    ${photoButton}
    <div class="shop-product-info"><span class="shop-category">${esc(product.category)}</span><h3>${esc(product.name)}</h3>
      ${colorControl}${sizeControl}
      <div class="shop-product-bottom"><strong data-shop-price>${money(initialVariant?.selling_price || 0)}</strong><button class="btn primary small" data-action="shop-add" data-id="${product.product_id}" ${initialVariant ? '' : 'disabled'}>Add to cart</button></div>
    </div></article>`;
}

function updateShopProductSelection(card, product, resetSize) {
  const colorSelect = card.querySelector('[data-shop-color]');
  const sizeSelect = card.querySelector('[data-shop-size]');
  const colorId = colorSelect?.value || card.querySelector('[data-shop-color-static]')?.dataset.colorId || '';
  const colorVariants = product.variants.filter(variant => String(variant.color_id ?? 'null') === colorId);
  let sizeId;
  if (sizeSelect) {
    if (resetSize || !colorVariants.some(variant => String(variant.size_id ?? 'null') === sizeSelect.value)) {
      sizeSelect.innerHTML = colorVariants.map(variant => `<option value="${esc(variant.size_id ?? 'null')}">${esc(variant.size || 'One size')}</option>`).join('');
    }
    sizeId = sizeSelect.value;
  } else {
    const sizeDisplay = card.querySelector('[data-shop-size-static]');
    if (sizeDisplay) {
      sizeId = colorVariants[0]?.size_id;
      sizeDisplay.dataset.sizeId = sizeId ?? '';
      sizeDisplay.querySelector('strong').textContent = colorVariants[0]?.size || 'One size';
    }
  }
  const selected = colorVariants.find(variant => String(variant.size_id ?? 'null') === String(sizeId));
  card.querySelector('[data-shop-price]').textContent = selected ? money(selected.selling_price) : money(0);
  card.querySelector('[data-action="shop-add"]').disabled = !selected;
}

function shopVariantSelection(card, product) {
  const colorId = card.querySelector('[data-shop-color]')?.value ||
    card.querySelector('[data-shop-color-static]')?.dataset.colorId || '';
  const sizeId = card.querySelector('[data-shop-size]')?.value ||
    card.querySelector('[data-shop-size-static]')?.dataset.sizeId || '';
  return product.variants.find(variant =>
    String(variant.color_id ?? 'null') === colorId && String(variant.size_id ?? 'null') === sizeId
  );
}

function allocateShopVariantSources(sources, quantity) {
  let remaining = quantity;
  const allocations = [];
  for (const source of sources) {
    const allocated = Math.min(Number(source.quantity), remaining);
    if (allocated > 0) allocations.push({ variant_id: source.variant_id, quantity: allocated });
    remaining -= allocated;
    if (remaining === 0) break;
  }
  if (remaining > 0) throw new Error('There is not enough stock at this branch.');
  return allocations;
}

async function loadCustomerOrders() {
  const container = document.querySelector('#shop-orders-content');
  if (!container || !state.shop.customer) return;
  try {
    const result = await api('/api/customer/orders');
    container.innerHTML = result.orders.length ? result.orders.map(order => `<article class="shop-order-item"><div><strong>${esc(order.order_number)}</strong><span class="status-pill shop-order-status ${esc(order.status)}">${esc(order.status)}</span><small>${esc(order.branch_name)} · ${dateTime(order.created_at)}</small></div><div>${order.items.map(item => `<small>${esc(item.product_name_snapshot)} · ${item.quantity} × ${money(item.unit_price)}</small>`).join('')}<strong>${money(order.grand_total)}</strong>${order.status === 'pending' ? `<small>Reserved until ${dateTime(order.expires_at)}</small>` : ''}</div></article>`).join('') : '<div class="empty-state"><strong>No orders yet</strong><p>Your orders will appear here.</p></div>';
  } catch (error) {
    container.innerHTML = `<div class="error-card"><strong>Could not load orders</strong><p>${esc(error.message)}</p></div>`;
  }
}

async function initialize() {
  const result = await api('/api/bootstrap');
  state.csrf = result.csrf_token;
  state.branding = result.branding || { system_name: result.app_name, system_logo_path: '/assets/shop-symbol.png' };
  state.user = result.user;
  if (!state.user) {
    renderLogin(result.setup_required);
    return;
  }
  state.catalog = result.catalog;
  renderShell();
  await renderPage();
}

const navItems = [
  ['dashboard', 'Dashboard', '◫'],
  ['pos', 'POS · Sales', '▣'],
  ['products', 'Products & stock', '◇'],
  ['sales', 'Sales & receipts', '▤'],
  ['staff', 'Staff', '♙', 'manager'],
  ['operations', 'Staff operations', '✓'],
  ['branches', 'Branches', '⌖', 'manager'],
  ['movements', 'Stock history', '↕', 'manager'],
  ['audit', 'Audit log', '◌', 'manager'],
  ['contacts', 'Customer phones', '☎', 'manager'],
  ['finance', 'Finance', '◌', 'manager'],
  ['orders', 'Customer orders', '▧', 'manager'],
  ['settings', 'Settings', '⚙', 'manager'],
];

function renderShell() {
  const items = navItems.filter(item => !item[3] || state.user.role === 'manager');
  app.innerHTML = `<div class="layout">
    <aside class="sidebar" id="sidebar">
      <div class="side-brand"><span class="brand-mark"><img src="${esc(state.branding?.system_logo_path || '/assets/shop-symbol.png')}" alt=""></span><div><strong>${esc(state.branding?.system_name || 'International Trend Unisex')}</strong><small>RETAIL MANAGEMENT</small></div></div>
      <div class="branch-chip"><span class="live-dot"></span>${esc(state.user.branch_name || 'Manager')}</div>
      <nav>${items.map(([id, label, icon]) => `<button class="nav-link ${state.page === id ? 'active' : ''}" data-page="${id}"><span class="nav-icon">${icon}</span>${label}</button>`).join('')}</nav>
      <div class="side-bottom"><div class="user-card">${avatarMarkup(state.user, 'avatar')}<div class="user-detail"><strong>${esc(state.user.full_name)}</strong><small>${state.user.role === 'manager' ? 'Manager' : 'Employee'}</small></div><button class="icon-btn" data-action="change-password" title="Change password">🔒</button><button class="logout" data-action="logout" title="Sign out">↪ <span>Logout</span></button></div><small class="version">INTERNATIONAL TREND · TZS</small></div>
    </aside>
    <main class="main-area"><header class="topbar"><button class="mobile-menu" data-action="menu">☰</button><div><span class="top-title" id="page-title">Dashboard</span><small class="top-date">${new Date().toLocaleDateString('en-TZ', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })}</small></div><div class="top-right"><span class="secure-label"><i></i> System online</span><button class="icon-btn notification-bell" data-action="notifications" title="Notifications">🔔<span class="notification-badge" hidden>0</span></button>${installButton()}${avatarMarkup(state.user, 'top-avatar')}</div></header><section class="page-content" id="page-content"></section></main>
  </div>`;
  app.querySelectorAll('[data-page]').forEach(el => el.addEventListener('click', () => {
    navigateToPage(el.dataset.page);
  }));
  const posLink = app.querySelector('[data-page="pos"]');
  const prefetchPosProducts = () => {
    const branchId = state.user.role === 'manager' ? (state.posBranch || state.user.branch_id) : state.user.branch_id;
    api(`/api/products?branch_id=${branchId}`)
      .catch(error => console.warn('POS product prefetch failed:', error));
  };
  posLink.addEventListener('pointerenter', prefetchPosProducts, { once: true });
  posLink.addEventListener('focus', prefetchPosProducts, { once: true });
  refreshNotificationBell();
}

function navigateToPage(page) {
  state.page = page;
  document.querySelector('#sidebar')?.classList.remove('open');
  document.querySelectorAll('.nav-link').forEach(el => el.classList.toggle('active', el.dataset.page === page));
  renderPage();
}

async function renderPage() {
  const previous = document.querySelector('#page-content');
  const target = document.createElement('section');
  target.id = 'page-content';
  target.className = 'page-content';
  previous.replaceWith(target);
  const page = state.page;
  const titles = { dashboard: 'Dashboard', pos: 'POS · Sales', products: 'Products & stock', sales: 'Sales & receipts', staff: 'Staff', operations: 'Staff operations', branches: 'Branches', movements: 'Stock history', audit: 'Audit log', contacts: 'Customer phones', finance: 'Finance', orders: 'Customer orders', settings: 'Settings' };
  document.querySelector('#page-title').textContent = titles[page] || 'Dashboard';
  target.innerHTML = '<div class="loading-block">Opening page...</div>';
  try {
    if (page === 'dashboard') await dashboard(target);
    if (page === 'pos') await pos(target);
    if (page === 'products') await products(target);
    if (page === 'sales') await sales(target);
    if (page === 'staff') await staff(target);
    if (page === 'operations') await operations(target);
    if (page === 'branches') await branches(target);
    if (page === 'movements') await movements(target);
    if (page === 'audit' && state.user.role === 'manager') await auditPage(target);
    if (page === 'contacts' && state.user.role === 'manager') await customerPhones(target);
    if (page === 'finance' && state.user.role === 'manager') await finance(target);
    if (page === 'orders' && state.user.role === 'manager') await managerOrders(target);
    if (page === 'settings' && state.user.role === 'manager') await managerSettings(target);
  } catch (error) {
    target.innerHTML = `<div class="error-card"><strong>Could not load data</strong><p>${esc(error.message)}</p><button class="btn secondary" data-action="reload">Try again</button></div>`;
  }
}

function pageHeading(kicker, title, copy, action = '') {
  return `<div class="page-heading"><div><p class="eyebrow">${kicker}</p><h1>${title}</h1><p class="muted">${copy}</p></div>${action}</div>`;
}

async function dashboard(target) {
  const [data, notificationResult] = await Promise.all([
    api(`/api/dashboard${state.user.role === 'manager' && state.dashboardBranch ? `?branch_id=${encodeURIComponent(state.dashboardBranch)}` : ''}`),
    Promise.resolve(null),
  ]);
  const performanceResult = state.user.role === 'manager' ? await api('/api/staff/performance') : null;
  const backupResult = state.user.role === 'manager' ? await api('/api/backups') : null;
  const myTargetResult = state.user.role === 'employee' ? await api('/api/my-target') : null;
  const settings = notificationResult?.settings;
  const stat = (label, value, note, icon, tone) => `<article class="stat-card"><div class="stat-top"><span>${label}</span><span class="stat-icon ${tone}">${icon}</span></div><strong>${value}</strong><small>${note}</small></article>`;
  const trend = data.daily_trend || [];
  const maxTrend = Math.max(...trend.flatMap(day => [Number(day.sales), Number(day.expenses)]), 1);
  const trendBars = trend.map(day => {
    const salesHeight = Math.max(4, Math.round(Number(day.sales) / maxTrend * 120));
    const expenseHeight = Math.max(4, Math.round(Number(day.expenses) / maxTrend * 120));
    return `<div class="dashboard-bar-column" title="${esc(day.date)}"><div class="dashboard-bar-pair"><span class="dashboard-bar sales-bar" style="height:${salesHeight}px" aria-label="${esc(day.label)} sales ${money(day.sales)}"></span><span class="dashboard-bar expense-bar" style="height:${expenseHeight}px" aria-label="${esc(day.label)} expenses ${money(day.expenses)}"></span></div><small>${esc(day.label)}</small></div>`;
  }).join('');
  const weekSales = trend.reduce((sum, day) => sum + Number(day.sales || 0), 0);
  const weekExpenses = trend.reduce((sum, day) => sum + Number(day.expenses || 0), 0);
  const totalWeek = weekSales + weekExpenses;
  const salesShare = totalWeek ? Math.round(weekSales / totalWeek * 100) : 0;
  const expenseShare = totalWeek ? 100 - salesShare : 0;
  const dashboardBranchControl = state.user.role === 'manager' ? `<select id="dashboard-branch" class="filter-select"><option value="">All branches</option>${state.catalog.branches.map(branch => `<option value="${branch.id}" ${String(branch.id) === String(state.dashboardBranch || '') ? 'selected' : ''}>${esc(branch.name)}</option>`).join('')}</select>` : '';
  target.innerHTML = `${pageHeading('DASHBOARD', `Welcome, ${esc(state.user.full_name.split(' ')[0])} 👋`, "Here is your store's activity summary for today.", dashboardBranchControl)}
    <div class="stat-grid">${stat("Today's revenue", money(data.today.revenue), `${data.today.sales} receipts today`, '↗', 'mint')}${stat('Total stock', data.stock_units.toLocaleString('en-TZ'), 'Units in stock', '◇', 'blue')}${stat('Low stock', data.low_stock, 'Products at or below reorder level', '!', 'orange')}${data.staff_count !== null ? stat('Staff members', data.staff_count, 'Active accounts', '♙', 'purple') : ''}</div>
    <div class="dashboard-chart-grid">
      <section class="section-card dashboard-sales-chart">
        <div class="section-head"><div><h2>Sales & expenses</h2><p>Last 7 days</p></div><div class="dashboard-chart-total"><strong>${money(weekSales)}</strong><small>Sales this week</small></div></div>
        <div class="dashboard-chart-layout">
          <div class="dashboard-bar-chart">${trendBars}</div>
          <div class="dashboard-chart-legend"><span><i class="sales-dot"></i>Sales</span><span><i class="expense-dot"></i>Expenses</span></div>
        </div>
      </section>
      <section class="section-card dashboard-summary">
        <div class="section-head"><div><h2>Weekly overview</h2><p>Sales compared with expenses</p></div></div>
        <div class="dashboard-donut" style="--sales-share:${salesShare}%"><div><strong>${salesShare}%</strong><small>Sales</small></div></div>
        <div class="dashboard-summary-list">
          <div><span><i class="sales-dot"></i>Sales</span><strong>${money(weekSales)}</strong></div>
          <div><span><i class="expense-dot"></i>Expenses</span><strong>${money(weekExpenses)}</strong></div>
          <div><span>Balance</span><strong class="${weekSales - weekExpenses < 0 ? 'negative' : 'positive'}">${money(weekSales - weekExpenses)}</strong></div>
        </div>
        ${state.user.role === 'manager' ? `<button class="btn secondary full" data-page="finance">Open finance <span>→</span></button>` : ''}
      </section>
    </div>
    <div class="section-card"><div class="section-head"><div><h2>Recent sales</h2><p>Latest activity at your branch</p></div><button class="text-btn" data-page="sales">View all <span>→</span></button></div>
    ${data.latest_sales.length ? `<div class="table-wrap"><table><thead><tr><th>Receipt</th><th>Employee</th><th>Date</th><th>Total</th><th></th></tr></thead><tbody>${data.latest_sales.map(s => `<tr><td><strong class="receipt-code">${esc(s.receipt_number)}</strong></td><td>${esc(s.employee_name)}</td><td>${dateTime(s.sold_at)}</td><td><strong>${money(s.grand_total)}</strong></td><td><button class="icon-btn" data-action="receipt" data-id="${s.id}" title="View receipt">↗</button></td></tr>`).join('')}</tbody></table></div>` : '<div class="empty-state"><span>▤</span><strong>No sales yet</strong><p>Completed sales will appear here.</p></div>'}</div>
    <div class="quick-actions"><div><span class="quick-icon">▣</span><div><strong>Ready to make a sale?</strong><small>Open the POS to start recording sales.</small></div></div><button class="btn primary" data-page="pos">Open POS <span>→</span></button></div>
    ${settings ? `<div class="section-card notification-settings"><div class="section-head"><div><h2>Notification settings</h2><p>Choose which manager notifications are sent and where email alerts go.</p></div></div><form id="notification-settings-form" class="notification-form">
      <label class="notification-email">Manager notification email<input name="manager_notification_email" type="email" required maxlength="190" value="${esc(settings.manager_notification_email)}"></label>
      <label class="notification-email">Sender name<input name="mail_sender_name" type="text" required maxlength="120" value="${esc(settings.mail_sender_name || 'International Trend Unisex')}"></label>
      <label class="notification-email">Gmail App Password<input name="smtp_app_password" type="password" autocomplete="new-password" maxlength="128" placeholder="${settings.smtp_password_configured ? 'Configured — leave blank to keep current password' : 'Enter a new Google App Password'}"><small class="muted">${settings.smtp_password_configured ? 'Password is saved securely and never shown. Leave blank to keep it.' : 'Not configured yet. Password is encrypted before saving.'}</small></label>
      <label class="notification-toggle"><input name="sale_receipt_email_enabled" type="checkbox" ${settings.sale_receipt_email_enabled ? 'checked' : ''}><span>Email each completed sale receipt</span></label>
      <label class="notification-toggle"><input name="stock_added_notice_enabled" type="checkbox" ${settings.stock_added_notice_enabled ? 'checked' : ''}><span>Show a message when stock is added</span></label>
      <label class="notification-toggle"><input name="stock_added_email_enabled" type="checkbox" ${settings.stock_added_email_enabled ? 'checked' : ''}><span>Email the manager when stock is restocked</span></label>
      <label class="notification-toggle"><input name="low_stock_email_enabled" type="checkbox" ${settings.low_stock_email_enabled ? 'checked' : ''}><span>Email a low-stock alert at 4 units or fewer</span></label>
      <div class="notification-actions"><button class="btn primary" type="submit">Save notification settings</button><button class="btn secondary" type="button" data-action="test-email">Send test email</button></div>
    </form></div>` : ''}`;
  if (performanceResult) {
    const performanceRows = performanceResult.performance.map(person => `<tr><td><strong>${esc(person.full_name)}</strong></td><td>${esc(person.branch_name || '—')}</td><td>${person.sales_count}</td><td><strong>${money(person.revenue)}</strong><small class="table-sub">Target ${money(person.revenue_target)} · ${person.revenue_progress}%</small></td><td>${person.units_sold}</td><td>${money(person.commission_amount)}</td></tr>`).join('');
    target.querySelector('.quick-actions')?.insertAdjacentHTML('beforebegin', `<section class="section-card table-card"><div class="section-head"><div><h2>Employee performance</h2><p>Revenue performance from ${esc(performanceResult.from)} to ${esc(performanceResult.to)} · Commission shown from active targets</p></div></div><div class="table-wrap"><table><thead><tr><th>Employee</th><th>Branch</th><th>Sales</th><th>Revenue / progress</th><th>Units</th><th>Commission</th></tr></thead><tbody>${performanceRows || '<tr><td colspan="6"><div class="empty-state">No employee sales in this period</div></td></tr>'}</tbody></table></div></section>`);
  }
  if (myTargetResult?.target) {
    const targetProgress = Math.min(100, Number(myTargetResult.target.revenue_progress || 0));
    target.querySelector('.dashboard-chart-grid')?.insertAdjacentHTML('beforebegin', `<section class="section-card employee-target-card"><div class="section-head"><div><h2>My revenue target</h2><p>${esc(myTargetResult.target.month)} · Monthly performance</p></div><strong>${targetProgress}%</strong></div><div class="target-progress-track"><span style="width:${targetProgress}%"></span></div><div class="employee-target-stats"><span>Revenue<strong>${money(myTargetResult.target.revenue)} / ${money(myTargetResult.target.revenue_target)}</strong></span><span>Commission<strong>${money(myTargetResult.target.commission_amount)}</strong></span></div></section>`);
  }
  if (backupResult) {
    const latest = backupResult.backups[0];
    target.querySelector('.notification-settings')?.insertAdjacentHTML('afterend', `<section class="section-card backup-card"><div class="section-head"><div><h2>Database backups</h2><p>${latest ? `Last backup: ${dateTime(latest.modified_at)}` : 'No database backup found'}</p></div><div>${latest ? `<a class="btn secondary small" href="${esc(latest.download_url)}">Download latest</a>` : ''}<button class="btn primary small" data-action="create-backup">Create backup</button></div></div><div class="table-wrap"><table><thead><tr><th>Backup file</th><th>Size</th><th>Created</th><th></th></tr></thead><tbody>${backupResult.backups.slice(0, 5).map(file => `<tr><td>${esc(file.name)}</td><td>${Math.round(Number(file.size || 0) / 1024)} KB</td><td>${dateTime(file.modified_at)}</td><td><a class="text-btn" href="${esc(file.download_url)}">Download</a></td></tr>`).join('') || '<tr><td colspan="4"><div class="empty-state">No backups found.</div></td></tr>'}</tbody></table></div></section>`);
    target.querySelector('[data-action="create-backup"]')?.addEventListener('click', async event => { event.target.disabled = true; try { await api('/api/backups/create', { method: 'POST', body: {} }); toast('Backup created successfully.'); await dashboard(target); } catch (error) { toast(error.message, true); event.target.disabled = false; } });
  }
  bindNavigation(target);
  target.querySelector('#dashboard-branch')?.addEventListener('change', event => { state.dashboardBranch = event.target.value; dashboard(target); });
  const form = target.querySelector('#notification-settings-form');
  if (form) form.onsubmit = async event => {
    event.preventDefault();
    const values = new FormData(form);
    try {
      await api('/api/settings', { method: 'POST', body: {
        manager_notification_email: values.get('manager_notification_email'),
        mail_sender_name: values.get('mail_sender_name'),
        smtp_app_password: values.get('smtp_app_password'),
        sale_receipt_email_enabled: values.has('sale_receipt_email_enabled'),
        stock_added_notice_enabled: values.has('stock_added_notice_enabled'),
        stock_added_email_enabled: values.has('stock_added_email_enabled'),
        low_stock_email_enabled: values.has('low_stock_email_enabled'),
      } });
      toast('Notification settings saved.');
    } catch (error) { toast(error.message, true); }
  };
  const testEmailButton = target.querySelector('[data-action="test-email"]');
  if (testEmailButton) testEmailButton.onclick = async () => {
    testEmailButton.disabled = true;
    try {
      await api('/api/settings/test-email', { method: 'POST', body: {} });
      toast('Test email accepted by Gmail. Check the manager inbox.');
    } catch (error) { toast(error.message, true); }
    finally { testEmailButton.disabled = false; }
  };
}

async function pos(target) {
  if (state.user.role === 'employee') {
    const attendance = await api('/api/attendance/status');
    if (!attendance.can_use_pos) {
      target.innerHTML = `${pageHeading('POINT OF SALE', 'POS locked', 'Clock in before using the POS. Your manager can reopen your shift if you need to return later today.')}<section class="section-card empty-state"><span>🔒</span><strong>POS is unavailable</strong><p>Clock in from Staff operations, then return here to make sales.</p><button class="btn primary" data-page="operations">Open Staff operations</button></section>`;
      bindNavigation(target);
      return;
    }
  }
  state.posBranch ||= String(state.user.branch_id || '');
  const branchId = state.user.role === 'manager' ? state.posBranch : state.user.branch_id;
  const result = await api(`/api/products${branchId ? `?branch_id=${branchId}` : ''}`);
  state.products = result.products.filter(p => Number(p.available_quantity) > 0);
  state.cart = [];
  const productsList = state.products;
  const productStyles = groupPosProducts(productsList);
  const categories = [...new Set(productStyles.map(style => style.category || 'Uncategorized'))].sort((a, b) => a.localeCompare(b));
  const categoryFilters = [
    `<button type="button" class="pos-category-filter active" data-pos-category="" aria-pressed="true">All styles <span>${productStyles.length}</span></button>`,
    ...categories.map(category => {
      const count = productStyles.filter(style => (style.category || 'Uncategorized') === category).length;
      return `<button type="button" class="pos-category-filter" data-pos-category="${esc(category)}" aria-pressed="false">${esc(category)} <span>${count}</span></button>`;
    }),
  ].join('');
  const branchControl = state.user.role === 'manager' ? `<select id="pos-branch" class="filter-select">${state.catalog.branches.map(b => `<option value="${b.id}" ${String(b.id) === String(branchId) ? 'selected' : ''}>${esc(b.name)}</option>`).join('')}</select>` : '<span class="pos-date">● POS ready</span>';
  target.innerHTML = `${pageHeading('POINT OF SALE', 'New sale', 'Select products to add them to the cart. Stock is deducted when the sale is completed.', branchControl)}
    <div class="pos-layout" id="pos-layout"><div class="pos-products"><div class="search-wrap"><span>⌕</span><input id="pos-search" placeholder="Search by name, SKU, color, or size..." aria-label="Search POS products"></div><nav class="pos-category-filters" id="pos-category-filters" aria-label="Filter products by category">${categoryFilters}</nav><div class="pos-product-grid" id="pos-product-grid">${productCards(productStyles)}</div></div>
    <aside class="cart-panel" id="pos-cart-panel" tabindex="-1" hidden><div class="cart-head"><div><h2>Cart</h2><p><span id="cart-count">0</span> items</p></div><button class="text-btn" data-action="clear-cart">Clear all</button></div><div class="cart-items" id="cart-items"><div class="cart-empty"><span>▣</span><p>Select a product to start a sale</p></div></div>
    <div class="cart-summary"><div><span>Subtotal</span><strong id="cart-subtotal">0 TZS</strong></div><div><span>Discount</span><strong id="cart-discount">0 TZS</strong></div><div class="total-row"><span>Total</span><strong id="cart-total">0 TZS</strong></div>
    <label class="compact-label">Customer name<input id="customer-name" type="text" required maxlength="160" autocomplete="name" list="customer-name-suggestions" placeholder="Customer name"></label>
    <datalist id="customer-name-suggestions"></datalist>
    <label class="compact-label">Customer phone number<input id="customer-phone" type="tel" value="+255" required maxlength="24" pattern="[+]?[0-9][0-9 \\(\\)\\.\\-]{5,22}[0-9]" title="Enter a phone number with 7 to 15 digits." autocomplete="tel" inputmode="tel" list="customer-phone-suggestions" placeholder="+255712345678"></label>
    <datalist id="customer-phone-suggestions"></datalist>
    <div class="pos-customer-summary" id="pos-customer-summary" role="status" hidden></div>
    <label class="compact-label">Payment method<select id="payment-method"><option value="cash">Cash</option><option value="mobile_money">Mobile money</option><option value="bank">Bank transfer</option><option value="card">Card</option><option value="other">Other</option></select></label>
    <button class="btn primary full checkout-btn" id="checkout" data-action="checkout" disabled>Complete sale <span>→</span></button></div></aside></div>
    <button type="button" class="pos-cart-fab" id="pos-cart-fab" aria-label="Open cart" title="Open cart" hidden>
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 4h2l2.2 10.1a2 2 0 0 0 2 1.6h8.4a2 2 0 0 0 1.9-1.4L21 8H6"/><circle cx="10" cy="20" r="1.2"/><circle cx="18" cy="20" r="1.2"/></svg>
      <span class="pos-cart-fab-count" id="pos-cart-fab-count">0</span>
    </button>`;
  target.querySelector('#pos-cart-fab').addEventListener('click', () => {
    const cartPanel = target.querySelector('#pos-cart-panel');
    cartPanel.scrollIntoView({ behavior: 'smooth', block: 'center' });
    cartPanel.focus({ preventScroll: true });
  });
  target.querySelector('#pos-branch')?.addEventListener('change', event => {
    if (state.cart.length && !confirm('Changing branches will clear the current cart. Continue?')) {
      event.target.value = branchId;
      return;
    }
    state.posBranch = event.target.value;
    pos(target);
  });
  const productGrid = target.querySelector('#pos-product-grid');
  const customerNameInput = target.querySelector('#customer-name');
  const customerPhoneInput = target.querySelector('#customer-phone');
  const customerNameSuggestions = target.querySelector('#customer-name-suggestions');
  const customerPhoneSuggestions = target.querySelector('#customer-phone-suggestions');
  const customerSummary = target.querySelector('#pos-customer-summary');
  let customerMatches = [];
  let customerLookupTimer;
  let customerLookupVersion = 0;
  const applyCustomerMatch = (mode, value) => {
    const match = customerMatches.find(customer => mode === 'phone'
      ? String(customer.phone).replace(/\D/g, '') === String(value).replace(/\D/g, '')
      : String(customer.name || '').trim().toLowerCase() === String(value).trim().toLowerCase());
    if (!match) return false;
    customerNameInput.value = match.name || '';
    customerPhoneInput.value = match.phone || '';
    customerSummary.innerHTML = `<div class="pos-customer-summary-heading"><span class="pos-returning-label">Returning customer</span><strong>${esc(match.name || match.phone)}</strong></div><div class="pos-customer-summary-details"><span>${Number(match.purchase_count || 0)} previous purchases</span><strong>${money(match.total_spent)}</strong></div><small>Last purchase: ${dateTime(match.last_sale_at)}</small>`;
    customerSummary.hidden = false;
    return true;
  };
  const searchCustomers = (mode, value) => {
    clearTimeout(customerLookupTimer);
    const version = ++customerLookupVersion;
    const query = value.trim();
    const minimumLength = mode === 'phone' ? 3 : 2;
    customerMatches = [];
    customerSummary.hidden = true;
    customerSummary.replaceChildren();
    customerNameSuggestions.replaceChildren();
    customerPhoneSuggestions.replaceChildren();
    if ((mode === 'phone' && query.replace(/\D/g, '').length < minimumLength) || (mode === 'name' && query.length < minimumLength)) {
      return;
    }
    customerLookupTimer = setTimeout(async () => {
      try {
        const result = await api(`/api/customer-lookup?by=${mode}&query=${encodeURIComponent(query)}`);
        if (version !== customerLookupVersion) return;
        customerMatches = result.customers;
        customerNameSuggestions.innerHTML = customerMatches.filter(customer => customer.name).map(customer =>
          `<option value="${esc(customer.name)}" label="${esc(customer.phone)}"></option>`
        ).join('');
        customerPhoneSuggestions.innerHTML = customerMatches.map(customer =>
          `<option value="${esc(customer.phone)}" label="${esc(customer.name || 'Customer')}"></option>`
        ).join('');
        applyCustomerMatch(mode, query);
      } catch (error) {
        if (version === customerLookupVersion) toast(error.message, true);
      }
    }, 250);
  };
  customerPhoneInput.addEventListener('input', () => {
    searchCustomers('phone', customerPhoneInput.value);
  });
  customerNameInput.addEventListener('input', () => {
    searchCustomers('name', customerNameInput.value);
  });
  customerPhoneInput.addEventListener('change', () => applyCustomerMatch('phone', customerPhoneInput.value));
  customerNameInput.addEventListener('change', () => applyCustomerMatch('name', customerNameInput.value));
  productGrid.addEventListener('change', event => {
    const select = event.target.closest('[data-pos-color], [data-pos-size]');
    if (!select) return;
    const style = productStyles.find(item => Number(item.product_id) === Number(select.dataset.productId));
    const card = select.closest('.pos-product');
    if (style && card) updatePosProductSelection(card, style, select.hasAttribute('data-pos-color'));
  });
  const filterPosProducts = () => {
    const q = target.querySelector('#pos-search').value.trim().toLowerCase();
    const activeCategory = target.querySelector('.pos-category-filter.active')?.dataset.posCategory || '';
    const filtered = productStyles.filter(style => {
      const matchesCategory = !activeCategory || (style.category || 'Uncategorized') === activeCategory;
      const matchesSearch = [style.name, style.category, ...style.variants.flatMap(variant => [
        variant.color, variant.size, ...variant.stock_sources.flatMap(source => [source.product.sku, source.product.barcode]),
      ])].join(' ').toLowerCase().includes(q);
      return matchesCategory && matchesSearch;
    });
    productGrid.innerHTML = productCards(filtered);
    bindProductCards(target, filtered);
  };
  target.querySelector('#pos-search').addEventListener('input', filterPosProducts);
  target.querySelectorAll('.pos-category-filter').forEach(button => button.addEventListener('click', () => {
    target.querySelectorAll('.pos-category-filter').forEach(filter => {
      const active = filter === button;
      filter.classList.toggle('active', active);
      filter.setAttribute('aria-pressed', String(active));
    });
    filterPosProducts();
  }));
  bindProductCards(target, productStyles);
  updateCart();
}

function productCards(products) {
  return products.length ? products.map(posProductCard).join('') : '<div class="empty-state"><span>◇</span><strong>No products in stock</strong><p>Add products from Products & stock.</p></div>';
}

function groupPosProducts(products) {
  const groups = new Map();
  for (const product of products) {
    const groupKey = `${String(product.name).trim().toLowerCase()}\0${product.category_id ?? ''}`;
    if (!groups.has(groupKey)) {
      groups.set(groupKey, {
        product_id: Number(product.product_id),
        name: product.name,
        category: product.category,
        description: product.description,
        image_path: product.image_path,
        variants_by_option: new Map(),
      });
    }
    const group = groups.get(groupKey);
    const optionKey = `${product.color_id ?? 'null'}:${product.size_id ?? 'null'}`;
    if (!group.variants_by_option.has(optionKey)) {
      group.variants_by_option.set(optionKey, {
        color_id: product.color_id,
        color: product.color,
        hex_code: product.hex_code,
        size_id: product.size_id,
        size: product.size,
        selling_price: Number(product.selling_price),
        available_quantity: 0,
        stock_sources: [],
      });
    }
    const variant = group.variants_by_option.get(optionKey);
    variant.available_quantity += Number(product.available_quantity);
    variant.stock_sources.push({
      variant_id: Number(product.variant_id),
      available_quantity: Number(product.available_quantity),
      product,
    });
  }
  return [...groups.values()].map(group => ({
    ...group,
    variants: [...group.variants_by_option.values()],
  }));
}

function posProductCard(product) {
  const colors = [...new Map(product.variants.map(variant => [
    String(variant.color_id ?? 'null'),
    variant,
  ])).values()];
  const initialColor = colors[0];
  const initialVariant = product.variants.find(variant =>
    String(variant.color_id ?? 'null') === String(initialColor?.color_id ?? 'null')
  ) || product.variants[0];
  const sizes = product.variants.filter(variant =>
    String(variant.color_id ?? 'null') === String(initialVariant?.color_id ?? 'null')
  );
  const colorOptions = colors.map(color =>
    `<option value="${esc(color.color_id ?? 'null')}">${esc(color.color || 'Any color')}</option>`
  ).join('');
  const sizeOptions = sizes.map(variant =>
    `<option value="${esc(variant.size_id ?? 'null')}">${esc(variant.size || 'One size')}</option>`
  ).join('');
  const hasSizeChoices = colors.some(color =>
    product.variants.filter(variant =>
      String(variant.color_id ?? 'null') === String(color.color_id ?? 'null')
    ).length > 1
  );
  const colorControl = colors.length > 1
    ? `<label class="pos-option-label"><span>Color</span><select data-pos-color data-product-id="${product.product_id}">${colorOptions}</select></label>`
    : `<div class="pos-option-value"><span>Color</span><strong data-pos-color-static data-color-id="${esc(initialVariant?.color_id ?? 'null')}">${esc(initialVariant?.color || 'Any color')}</strong></div>`;
  const sizeControl = hasSizeChoices
    ? `<label class="pos-option-label"><span>Size</span><select data-pos-size data-product-id="${product.product_id}">${sizeOptions}</select></label>`
    : `<div class="pos-option-value" data-pos-size-static data-size-id="${esc(initialVariant?.size_id ?? 'null')}"><span>Size</span><strong>${esc(initialVariant?.size || 'One size')}</strong></div>`;
  const productVisual = product.image_path
    ? `<img class="pos-product-image" src="${esc(product.image_path)}" alt="${esc(product.name)}">`
    : `<div class="pos-product-image-placeholder" style="--swatch:${/^#[0-9a-f]{6}$/i.test(initialVariant?.hex_code || '') ? initialVariant.hex_code : '#d8dfe4'}"><span>ITU</span></div>`;
  return `<article class="pos-product" data-product-id="${product.product_id}">
    <div class="pos-product-visual">${productVisual}<strong class="pos-price-badge" data-pos-price>${money(initialVariant?.selling_price)}</strong></div>
    <div class="pos-product-content">
      <div class="pos-product-heading"><span class="pos-product-category">${esc(product.category || 'Product')}</span><h3 class="pos-product-name">${esc(product.name)}</h3><p class="pos-product-description">${esc(product.description || 'Choose a color and size to add this item to the sale.')}</p></div>
      <div class="pos-product-options">${colorControl}${sizeControl}</div>
      <button class="btn primary small pos-product-add" type="button" data-pos-add="${product.product_id}">Add to cart</button>
    </div>
  </article>`;
}

function updatePosProductSelection(card, product, resetSize) {
  const colorSelect = card.querySelector('[data-pos-color]');
  const sizeSelect = card.querySelector('[data-pos-size]');
  const colorId = colorSelect?.value ||
    card.querySelector('[data-pos-color-static]')?.dataset.colorId || 'null';
  const colorVariants = product.variants.filter(variant =>
    String(variant.color_id ?? 'null') === colorId
  );
  let sizeId;
  if (sizeSelect) {
    if (resetSize || !colorVariants.some(variant =>
      String(variant.size_id ?? 'null') === sizeSelect.value
    )) {
      sizeSelect.innerHTML = colorVariants.map(variant =>
        `<option value="${esc(variant.size_id ?? 'null')}">${esc(variant.size || 'One size')}</option>`
      ).join('');
    }
    sizeId = sizeSelect.value;
  } else {
    const sizeDisplay = card.querySelector('[data-pos-size-static]');
    if (sizeDisplay) {
      sizeId = colorVariants[0]?.size_id ?? 'null';
      sizeDisplay.dataset.sizeId = sizeId;
      sizeDisplay.querySelector('strong').textContent = colorVariants[0]?.size || 'One size';
    }
  }
  const selected = colorVariants.find(variant =>
    String(variant.size_id ?? 'null') === String(sizeId)
  );
  card.querySelector('[data-pos-price]').textContent = money(selected?.selling_price);
}

function bindProductCards(target, products) {
  target.querySelectorAll('[data-pos-add]').forEach(button => button.addEventListener('click', () => {
    const style = products.find(item => Number(item.product_id) === Number(button.dataset.posAdd));
    const card = button.closest('.pos-product');
    if (!style || !card) return;
    const colorId = card.querySelector('[data-pos-color]')?.value ||
      card.querySelector('[data-pos-color-static]')?.dataset.colorId || 'null';
    const sizeId = card.querySelector('[data-pos-size]')?.value ||
      card.querySelector('[data-pos-size-static]')?.dataset.sizeId || 'null';
    const variant = style.variants.find(item =>
      String(item.color_id ?? 'null') === colorId && String(item.size_id ?? 'null') === sizeId
    );
    if (!variant) return toast('Choose an available color and size.', true);
    const source = variant.stock_sources.find(item => {
      const cartItem = state.cart.find(existing => Number(existing.variant_id) === item.variant_id);
      return Number(cartItem?.quantity || 0) < item.available_quantity;
    });
    if (!source) return toast('There is not enough stock to add another item.', true);
    const existing = state.cart.find(item => Number(item.variant_id) === source.variant_id);
    if (existing) existing.quantity++;
    else state.cart.push({
      ...source.product,
      quantity: 1,
      unit_price: Number(source.product.selling_price),
      discount_percent: 0,
    });
    updateCart();
  }));
}

function updateCart() {
  const container = document.querySelector('#cart-items');
  if (!container) return;
  const count = state.cart.reduce((sum, item) => sum + item.quantity, 0);
  const subtotal = state.cart.reduce((sum, item) => sum + Number(item.unit_price) * item.quantity, 0);
  const discount = state.cart.reduce((sum, item) => sum + Number(item.unit_price) * item.quantity * Number(item.discount_percent) / 100, 0);
  const cartPanel = document.querySelector('#pos-cart-panel');
  cartPanel.hidden = count === 0;
  document.querySelector('#pos-layout').classList.toggle('has-cart', count > 0);
  document.querySelector('#cart-count').textContent = count;
  const cartShortcut = document.querySelector('#pos-cart-fab');
  cartShortcut.hidden = count === 0;
  document.querySelector('#pos-cart-fab-count').textContent = count;
  cartShortcut.setAttribute('aria-label', `Open cart, ${count} ${count === 1 ? 'item' : 'items'}`);
  document.querySelector('#cart-subtotal').textContent = money(subtotal);
  document.querySelector('#cart-discount').textContent = money(discount);
  document.querySelector('#cart-total').textContent = money(subtotal - discount);
  document.querySelector('#checkout').disabled = count === 0;
  container.innerHTML = state.cart.length ? state.cart.map(item => `<div class="cart-item"><div class="cart-product"><strong>${esc(item.name)}</strong><small>${esc(item.color || '')} ${esc(item.size || '')} · List price: ${money(item.selling_price)}</small></div><div class="cart-controls"><button data-action="qty-minus" data-id="${item.variant_id}">−</button><span>${item.quantity}</span><button data-action="qty-plus" data-id="${item.variant_id}">+</button><button class="remove-item" data-action="remove-cart" data-id="${item.variant_id}">×</button></div><label class="unit-price-input">Selling price per item (TZS)<input type="number" min="0.01" max="999999999999.99" step="0.01" value="${Number(item.unit_price).toFixed(2)}" data-action="unit-price" data-id="${item.variant_id}"></label>${Number(state.user.discount_limit_percent) > 0 ? `<label class="discount-input">Additional discount % <input type="number" min="0" max="${state.user.discount_limit_percent}" step="1" value="${item.discount_percent}" data-action="discount" data-id="${item.variant_id}"></label>` : ''}</div>`).join('') : '<div class="cart-empty"><span>▣</span><p>Select a product to start a sale</p></div>';
  container.querySelectorAll('[data-action="qty-minus"],[data-action="qty-plus"],[data-action="remove-cart"]').forEach(button => button.addEventListener('click', () => {
    const item = state.cart.find(p => Number(p.variant_id) === Number(button.dataset.id));
    if (button.dataset.action === 'remove-cart' || (button.dataset.action === 'qty-minus' && item.quantity === 1)) state.cart = state.cart.filter(p => p !== item);
    else if (button.dataset.action === 'qty-minus') item.quantity--;
    else {
      const stock = Number(state.products.find(p => Number(p.variant_id) === Number(button.dataset.id)).available_quantity);
      if (item.quantity < stock) item.quantity++;
      else toast('There is not enough stock to add another item.', true);
    }
    updateCart();
  }));
  container.querySelectorAll('[data-action="discount"]').forEach(input => input.addEventListener('change', () => {
    const item = state.cart.find(p => Number(p.variant_id) === Number(input.dataset.id));
    item.discount_percent = Math.min(Number(state.user.discount_limit_percent), Math.max(0, Number(input.value) || 0));
    updateCart();
  }));
  container.querySelectorAll('[data-action="unit-price"]').forEach(input => input.addEventListener('change', () => {
    const item = state.cart.find(p => Number(p.variant_id) === Number(input.dataset.id));
    const price = Number(input.value);
    const discountLimit = Number(state.user.discount_limit_percent || 0);
    const minimumPrice = Number(item.discount_percent) >= 100 ? 0.01 : Number(item.selling_price) * (1 - discountLimit / 100) / (1 - Number(item.discount_percent) / 100);
    if (!Number.isFinite(price) || price <= 0 || price * (1 - Number(item.discount_percent) / 100) + 0.005 < minimumPrice) {
      toast(`Price is invalid or below your permitted minimum of ${money(minimumPrice)}.`, true);
    } else {
      item.unit_price = Math.round(price * 100) / 100;
    }
    updateCart();
  }));
}

async function products(target) {
  const [result, catalog] = await Promise.all([api(`/api/products${state.branch ? `?branch_id=${state.branch}` : ''}`), Promise.resolve(state.catalog)]);
  state.products = result.products;
  const manager = state.user.role === 'manager';
  const branchSelect = manager ? `<select id="branch-filter" class="filter-select"><option value="">All branches</option>${catalog.branches.map(b => `<option value="${b.id}" ${String(state.branch) === String(b.id) ? 'selected' : ''}>${esc(b.name)}</option>`).join('')}</select>` : '';
  const groups = groupInventoryProducts(result.products);
  const stat = (label, value, note, icon, tone) => `<article class="stat-card"><div class="stat-top"><span>${label}</span><span class="stat-icon ${tone}">${icon}</span></div><strong>${value}</strong><small>${note}</small></article>`;
  const totalUnits = result.products.reduce((sum, product) => sum + Number(product.quantity || 0), 0);
  const availableUnits = result.products.reduce((sum, product) => {
    const available = product.available_quantity == null ? product.quantity : product.available_quantity;
    return sum + Number(available || 0);
  }, 0);
  const lowRecords = result.products.filter(product => Number(product.quantity) <= Number(product.reorder_level)).length;
  const outRecords = result.products.filter(product => Number(product.quantity) === 0).length;
  target.innerHTML = `${pageHeading('CATALOG & INVENTORY', 'Products & stock', 'Review stock levels, reorder items, and inspect color and size availability.', `${branchSelect}<button class="btn secondary" data-action="export-products">Export CSV</button>${manager ? '<button class="btn primary" data-action="new-product">+ Add product</button>' : ''}`)}
    <div class="replenishment-stat-grid">
      ${stat('Units on hand', totalUnits.toLocaleString('en-TZ'), `${result.products.length} stock records`, '◇', 'blue')}
      ${stat('Available now', availableUnits.toLocaleString('en-TZ'), 'Excludes pending reserved stock', '✓', 'mint')}
      ${stat('Low stock', lowRecords.toLocaleString('en-TZ'), 'At or below reorder level', '!', 'orange')}
      ${stat('Out of stock', outRecords.toLocaleString('en-TZ'), 'No units currently available', '×', 'purple')}
    </div>
    <div class="replenishment-toolbar">
      <div class="search-wrap"><span>⌕</span><input id="product-search" placeholder="Search product, SKU, color, size, or branch..."></div>
      <div class="replenishment-filters" aria-label="Stock filters">
        <button type="button" class="replenishment-filter active" data-stock-filter="all">All stock</button>
        <button type="button" class="replenishment-filter" data-stock-filter="low">Low stock</button>
        <button type="button" class="replenishment-filter" data-stock-filter="out">Out of stock</button>
      </div>
      <span class="result-count" id="product-result-count">${groups.length} product groups · ${result.products.length} stock records</span>
      ${manager ? '<button class="btn secondary danger-text" data-action="archive-selected-products" disabled>Delete selected</button>' : ''}
    </div>
    <div class="inventory-group-list" id="products-body">${inventoryGroups(groups, manager)}</div>`;
  let stockFilter = 'all';
  const filterProducts = () => {
    const q = target.querySelector('#product-search').value.toLowerCase();
    const filtered = state.products.filter(p => {
      const matchesSearch = [p.name, p.category, p.color, p.size, p.sku, p.barcode, p.branch_name].join(' ').toLowerCase().includes(q);
      const quantity = Number(p.quantity || 0);
      const reorderLevel = Number(p.reorder_level || 0);
      const matchesStock = stockFilter === 'all'
        || (stockFilter === 'low' && quantity <= reorderLevel)
        || (stockFilter === 'out' && quantity === 0);
      return matchesSearch && matchesStock;
    });
    const filteredGroups = groupInventoryProducts(filtered);
    target.querySelector('#product-result-count').textContent = `${filteredGroups.length} product groups · ${filtered.length} stock records`;
    target.querySelector('#products-body').innerHTML = inventoryGroups(filteredGroups, manager);
    bindProductActions(target);
  };
  target.querySelector('#product-search').addEventListener('input', filterProducts);
  target.querySelectorAll('[data-stock-filter]').forEach(button => button.addEventListener('click', () => {
    stockFilter = button.dataset.stockFilter;
    target.querySelectorAll('[data-stock-filter]').forEach(control => control.classList.toggle('active', control === button));
    filterProducts();
  }));
  if (manager) target.querySelector('#branch-filter').addEventListener('change', e => { state.branch = e.target.value; products(target); });
  target.querySelector('[data-action="export-products"]').onclick = () => downloadCsv('inventory-report.csv', [['Product', 'Category', 'SKU', 'Color', 'Size', 'Branch', 'Quantity', 'Available', 'Reorder level', 'Selling price'], ...state.products.map(item => [item.name, item.category, item.sku, item.color, item.size, item.branch_name, item.quantity, item.available_quantity, item.reorder_level, item.selling_price])]);
  bindProductActions(target);
}

function groupInventoryProducts(products) {
  const groups = new Map();
  for (const product of products) {
    const nameKey = String(product.name || '').trim().toLowerCase();
    const categoryKey = product.category_id ?? String(product.category || '').trim().toLowerCase();
    const branchKey = product.branch_id ?? String(product.branch_name || '').trim().toLowerCase();
    const groupKey = `${nameKey}\0${categoryKey}\0${branchKey}`;
    if (!groups.has(groupKey)) {
      groups.set(groupKey, {
        name: product.name,
        category: product.category,
        branch_name: product.branch_name,
        image_path: product.image_path,
        hex_code: product.hex_code,
        products: [],
        options: new Map(),
      });
    }
    const group = groups.get(groupKey);
    group.products.push(product);
    const colorKey = product.color_id ?? String(product.color || '').trim().toLowerCase();
    const sizeKey = product.size_id ?? String(product.size || '').trim().toLowerCase();
    const optionKey = `${colorKey}\0${sizeKey}`;
    if (!group.options.has(optionKey)) {
      group.options.set(optionKey, {
        color: product.color,
        size: product.size,
        products: [],
      });
    }
    group.options.get(optionKey).products.push(product);
  }
  return [...groups.values()].map(group => {
    const variants = [...group.options.values()].map(option => ({
      ...option,
      quantity: option.products.reduce((sum, product) => sum + Number(product.quantity || 0), 0),
      lowCount: option.products.filter(product => Number(product.quantity) <= Number(product.reorder_level)).length,
      prices: [...new Set(option.products.map(product => Number(product.selling_price)))].sort((a, b) => a - b),
    })).sort((a, b) =>
      `${a.color || ''} ${a.size || ''}`.localeCompare(`${b.color || ''} ${b.size || ''}`)
    );
    return {
      ...group,
      product_ids: [...new Set(group.products.map(product => Number(product.product_id)))],
      variants,
      quantity: group.products.reduce((sum, product) => sum + Number(product.quantity || 0), 0),
      lowCount: group.products.filter(product => Number(product.quantity) <= Number(product.reorder_level)).length,
      outCount: variants.filter(variant => variant.quantity === 0).length,
    };
  }).sort((a, b) =>
    `${a.name} ${a.branch_name || ''}`.localeCompare(`${b.name} ${b.branch_name || ''}`)
  );
}

function inventoryGroups(groups, manager) {
  if (!groups.length) return '<div class="section-card"><div class="empty-state"><span>◇</span><strong>No products found</strong><p>Try a different search or add a product.</p></div></div>';
  return groups.map(group => `<details class="inventory-group">
    <summary class="inventory-group-summary">
      ${manager ? `<input class="product-select" type="checkbox" data-product-select data-product-ids="${esc(group.product_ids.join(','))}" aria-label="Select ${esc(group.name)}">` : ''}<span class="inventory-summary-product">${group.image_path ? `<img class="table-image" src="${esc(group.image_path)}" alt="">` : `<span class="product-color" style="--swatch:${/^#[0-9a-f]{6}$/i.test(group.hex_code || '') ? group.hex_code : '#d8dfe4'}"></span>`}<span><strong>${esc(group.name)}</strong><small>${esc(group.category || 'Uncategorized')} · ${esc(group.branch_name || 'No branch')}</small></span></span>
      <span class="inventory-summary-stat"><strong>${group.variants.length}</strong><small>color / size options</small></span>
      <span class="inventory-summary-stat"><strong>${group.quantity.toLocaleString()}</strong><small>units on hand</small></span>
      <span class="stock-pill ${group.quantity === 0 || group.lowCount ? 'low' : 'good'} inventory-stock-status"><span aria-hidden="true">${group.quantity === 0 ? '×' : group.lowCount ? '!' : '✓'}</span>${group.quantity === 0 ? 'Out of stock' : group.lowCount ? `${group.lowCount} low-stock records` : 'Stock OK'}</span>
      ${group.outCount > 0 && group.quantity > 0 ? `<small class="inventory-out-note">${group.outCount} variant${group.outCount === 1 ? '' : 's'} out of stock</small>` : ''}
      <span class="inventory-chevron" aria-hidden="true">⌄</span>
    </summary>
    <div class="inventory-options">${group.variants.map(variant => {
      const priceLabel = variant.prices.length > 1
        ? `${money(variant.prices[0])} – ${money(variant.prices[variant.prices.length - 1])}`
        : money(variant.prices[0] || 0);
      const records = variant.products.slice().sort((a, b) => String(a.sku).localeCompare(String(b.sku)));
      return `<details class="inventory-option">
        <summary class="inventory-option-summary">
          <strong class="inventory-option-name">${esc(variant.color || 'Any color')} <span>/</span> ${esc(variant.size || 'One size')}</strong>
          <span class="inventory-option-stat"><strong>${variant.quantity.toLocaleString()}</strong><small>units</small></span>
          <span class="inventory-option-stat"><strong>${records.length}</strong><small>stock records</small></span>
          <span class="inventory-option-stat inventory-option-price"><strong>${priceLabel}</strong><small>selling price</small></span>
          <span class="inventory-chevron" aria-hidden="true">⌄</span>
        </summary>
        <div class="inventory-record-wrap"><table class="inventory-record-table">
          <thead><tr><th>SKU / Barcode</th><th>Selling price</th><th>Stock</th>${manager ? '<th>Actions</th>' : ''}</tr></thead>
          <tbody>${records.map(product => `<tr>
            <td><strong>${esc(product.sku)}</strong><small>${esc(product.barcode || 'No barcode')}</small></td>
            <td>${money(product.selling_price)}</td>
            <td><span class="stock-pill ${Number(product.quantity) <= Number(product.reorder_level) ? 'low' : 'good'}">${Number(product.quantity).toLocaleString()}${Number(product.quantity) <= Number(product.reorder_level) ? ' · low' : ''}</span></td>
            ${manager ? `<td><div class="table-actions"><button class="icon-btn" data-action="stock-adjust" data-id="${product.variant_id}" title="Adjust stock" aria-label="Adjust stock for ${esc(product.sku)}">↕</button><button class="icon-btn" data-action="edit-product" data-id="${product.product_id}" title="Edit" aria-label="Edit ${esc(product.sku)}">✎</button><button class="icon-btn danger-text" data-action="archive-product" data-id="${product.product_id}" data-name="${esc(product.name)}" title="Archive product" aria-label="Archive ${esc(product.name)}">×</button></div></td>` : ''}
          </tr>`).join('')}</tbody>
        </table></div>
      </details>`;
    }).join('')}</div>
  </details>`).join('');
}

function bindProductActions(target) {
  target.querySelectorAll('[data-action="new-product"]').forEach(el => el.onclick = () => productDialog());
  target.querySelectorAll('[data-action="stock-adjust"]').forEach(el => el.onclick = () => stockDialog(el.dataset.id));
  target.querySelectorAll('[data-action="edit-product"]').forEach(el => el.onclick = () => editProductDialog(el.dataset.id));
  target.querySelectorAll('[data-action="archive-product"]').forEach(el => el.onclick = async () => {
    if (!confirm(`Archive "${el.dataset.name}"? Existing sales records will be preserved.`)) return;
    try { await api(`/api/products/${el.dataset.id}`, { method: 'DELETE' }); toast('Product archived.'); await products(target); } catch (error) { toast(error.message, true); }
  });
  const selectedButton = target.querySelector('[data-action="archive-selected-products"]');
  const updateSelectedButton = () => {
    const selected = target.querySelectorAll('[data-product-select]:checked');
    if (!selectedButton) return;
    selectedButton.disabled = selected.length === 0;
    selectedButton.textContent = selected.length ? `Delete selected (${selected.length})` : 'Delete selected';
  };
  target.querySelectorAll('[data-product-select]').forEach(checkbox => {
    checkbox.addEventListener('click', event => event.stopPropagation());
    checkbox.addEventListener('change', updateSelectedButton);
  });
  selectedButton?.addEventListener('click', async event => {
    event.stopPropagation();
    const ids = [...target.querySelectorAll('[data-product-select]:checked')]
      .flatMap(checkbox => checkbox.dataset.productIds.split(',').map(Number));
    const uniqueIds = [...new Set(ids)].filter(Boolean);
    if (!uniqueIds.length) return;
    if (!confirm(`Delete ${uniqueIds.length} selected product${uniqueIds.length === 1 ? '' : 's'}? Existing sales records will be preserved.`)) return;
    try {
      const result = await api('/api/products/archive', { method: 'POST', body: { product_ids: uniqueIds } });
      toast(`${result.archived_count} products deleted.`);
      await products(target);
    } catch (error) { toast(error.message, true); }
  });
}

function modal(content) {
  document.querySelector('#modal-root')?.remove();
  const root = document.createElement('div');
  root.id = 'modal-root';
  root.className = 'modal-backdrop';
  root.innerHTML = `<section class="modal">${content}</section>`;
  root.addEventListener('click', event => { if (event.target === root || event.target.closest('[data-action="close-modal"]')) root.remove(); });
  document.body.append(root);
  return root;
}

function productDialog() {
  const c = state.catalog;
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">PRODUCT CATALOG</p><h2>Add a new product</h2></div><button class="close-btn" data-action="close-modal">×</button></div><div class="product-stepper"><span class="active">1 Basic info</span><span>2 Photos</span><span>3 Variants</span><span>4 Review</span></div><form id="product-wizard-form" class="form-stack"><section data-step="1"><div class="form-grid"><label>Product name<input name="name" required placeholder="e.g. Classic Shirt"></label><label>Category<select name="category_id" required>${c.categories.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></label></div><label>Description (optional)<textarea name="description" rows="3"></textarea></label><div class="form-grid"><label>Stock branch<select name="branch_id" required>${c.branches.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></label><label>Low-stock alert level<input name="reorder_level" type="number" min="0" value="5"></label></div></section><section data-step="2" hidden><label class="upload-dropzone">Product photos<input id="wizard-images" type="file" accept="image/jpeg,image/png,image/webp" multiple required><strong>Choose at least 2 photos</strong><small>First photo becomes the POS cover image.</small></label><div id="wizard-image-preview" class="image-preview-list"></div></section><section data-step="3" hidden><div class="variant-header"><div><h3>Colors, sizes & stock</h3><p>Each color and size combination must be unique.</p></div><button class="btn secondary small" type="button" data-action="wizard-add-row">+ Add row</button></div><div id="wizard-rows">${variantRow(c)}</div><div class="form-grid"><label>Buying price (TZS)<input name="buying_price" type="number" min="0" step="1" value="0" required></label><label>Selling price (TZS)<input name="selling_price" type="number" min="1" step="1" value="0" required></label></div></section><section data-step="4" hidden><div id="wizard-review" class="product-review"></div></section><div class="modal-actions"><button type="button" class="btn secondary" data-action="wizard-back" hidden>Back</button><button type="button" class="btn secondary" data-action="wizard-next">Next</button><button class="btn primary" type="submit" data-action="wizard-save" hidden>Save product</button></div></form>`);
  let step = 1; let selectedImages = [];
  const form = root.querySelector('#product-wizard-form'); const rows = () => [...root.querySelectorAll('.variant-row')];
  const render = () => { root.querySelectorAll('[data-step]').forEach((section, index) => { section.hidden = index + 1 !== step; }); root.querySelectorAll('.product-stepper span').forEach((item, index) => item.classList.toggle('active', index + 1 === step)); root.querySelector('[data-action="wizard-back"]').hidden = step === 1; root.querySelector('[data-action="wizard-next"]').hidden = step === 4; root.querySelector('[data-action="wizard-save"]').hidden = step !== 4; if (step === 4) { const data = new FormData(form); const variantText = rows().map(row => `${row.querySelector('[name="color_id"] option:checked').textContent} / ${row.querySelector('[name="size_id"] option:checked').textContent} · ${row.querySelector('[name="quantity"]').value} units`).join('<br>'); root.querySelector('#wizard-review').innerHTML = `<h3>${esc(data.get('name'))}</h3><p>${esc(data.get('description') || 'No description')}</p><p><strong>Photos:</strong> ${selectedImages.length} · <strong>Buying:</strong> ${money(data.get('buying_price'))} · <strong>Selling:</strong> ${money(data.get('selling_price'))}</p><p><strong>Variants:</strong><br>${variantText}</p>`; } };
  const valid = () => { if (step === 1) return [...root.querySelectorAll('[data-step="1"] input, [data-step="1"] select')].every(item => item.reportValidity()); if (step === 2 && selectedImages.length < 2) { toast('Choose at least two product photos.', true); return false; } if (step === 3) { const seen = new Set(); for (const row of rows()) { const key = `${row.querySelector('[name="color_id"]').value}:${row.querySelector('[name="size_id"]').value}`; if (seen.has(key)) { toast('Each color and size combination must be unique.', true); return false; } seen.add(key); } return root.querySelector('[name="buying_price"]').reportValidity() && root.querySelector('[name="selling_price"]').reportValidity(); } return true; };
  const preview = () => { root.querySelector('#wizard-image-preview').innerHTML = selectedImages.map((file, index) => `<div class="image-preview-item"><img src="${URL.createObjectURL(file)}" alt="Photo ${index + 1}"><strong>${index === 0 ? 'Cover' : `Photo ${index + 1}`}</strong><button type="button" class="icon-btn danger-text" data-image-remove="${index}">×</button>${index ? `<button type="button" class="text-btn" data-image-cover="${index}">Make cover</button>` : ''}</div>`).join(''); };
  root.querySelector('#wizard-images').onchange = event => { selectedImages = [...event.target.files].filter(file => file.size); preview(); };
  root.querySelector('#wizard-image-preview').onclick = event => { const remove = event.target.closest('[data-image-remove]'); const cover = event.target.closest('[data-image-cover]'); if (remove) selectedImages.splice(Number(remove.dataset.imageRemove), 1); if (cover) { const [file] = selectedImages.splice(Number(cover.dataset.imageCover), 1); selectedImages.unshift(file); } preview(); };
  root.querySelector('[data-action="wizard-add-row"]').onclick = () => root.querySelector('#wizard-rows').insertAdjacentHTML('beforeend', variantRow(c));
  root.querySelector('#wizard-rows').addEventListener('click', event => { if (event.target.closest('[data-action="remove-variant"]') && rows().length > 1) event.target.closest('.variant-row').remove(); });
  root.querySelector('[data-action="wizard-back"]').onclick = () => { step--; render(); };
  root.querySelector('[data-action="wizard-next"]').onclick = () => { if (valid()) { step++; render(); } };
  form.onsubmit = async event => { event.preventDefault(); if (!valid()) return; const data = new FormData(form); const save = root.querySelector('[data-action="wizard-save"]'); save.disabled = true; save.textContent = 'Saving...'; try { const imagePaths = await Promise.all(selectedImages.map(async image => { const upload = new FormData(); upload.append('image', image); return (await api('/api/uploads', { method: 'POST', body: upload })).image_path; })); const variants = rows().map(row => ({ color_id: row.querySelector('[name="color_id"]').value, size_id: row.querySelector('[name="size_id"]').value, quantity: row.querySelector('[name="quantity"]').value, buying_price: data.get('buying_price'), selling_price: data.get('selling_price') })); const result = await api('/api/products', { method: 'POST', body: { name: data.get('name'), description: data.get('description'), category_id: data.get('category_id'), branch_id: data.get('branch_id'), reorder_level: data.get('reorder_level'), image_paths: imagePaths, variants } }); root.remove(); toast((result.notifications?.stock_added_notice ? 'Stock added.' : 'Product saved.') + notificationWarning(result.notifications)); await renderPage(); } catch (error) { save.disabled = false; save.textContent = 'Save product'; toast(error.message, true); } };
  render();
}

function productDialogLegacy() {
  const c = state.catalog;
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">PRODUCT CATALOG</p><h2>Add a new product</h2></div><button class="close-btn" data-action="close-modal">×</button></div>
    <form id="product-form" class="form-stack">
      <div class="form-grid"><label>Product name<input name="name" required placeholder="e.g. Classic Shirt"></label><label>Category<select name="category_id" required>${c.categories.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></label></div>
      <label>Description (optional)<textarea name="description" rows="2" placeholder="Brief product description"></textarea></label>
      <div class="form-grid"><label>Stock branch<select name="branch_id" required>${c.branches.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></label><label>Low-stock alert level<input name="reorder_level" type="number" min="0" value="5"></label></div>
      <div class="variant-header"><div><h3>Colors, sizes & stock</h3><p>Add each color and size combination under this one product.</p></div><button class="btn secondary small" type="button" data-action="add-variant-row">+ Add row</button></div>
      <div id="variant-rows">${variantRow(c)}</div>
      <div class="form-grid"><label>Buying price (TZS)<input name="buying_price" type="number" min="0" step="1" value="0" required></label><label>Selling price (TZS)<input name="selling_price" type="number" min="0" step="1" required></label></div>
      <label>Product photos<input name="images" type="file" accept="image/jpeg,image/png,image/webp" multiple required><small class="muted">Choose at least 2 photos. JPG, PNG, or WebP · maximum 4 MB each. The first photo is used in POS.</small></label>
      <div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary" type="submit">Save product</button></div>
    </form>`);
  root.querySelector('[data-action="add-variant-row"]').onclick = () => root.querySelector('#variant-rows').insertAdjacentHTML('beforeend', variantRow(c));
  root.querySelector('#variant-rows').addEventListener('click', e => {
    if (e.target.closest('[data-action="remove-variant"]')) {
      const rows = root.querySelectorAll('.variant-row');
      if (rows.length > 1) e.target.closest('.variant-row').remove();
    }
  });
  root.querySelector('#product-form').onsubmit = async event => {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const variants = [...root.querySelectorAll('.variant-row')].map(row => ({
      color_id: row.querySelector('[name="color_id"]').value,
      size_id: row.querySelector('[name="size_id"]').value,
      quantity: row.querySelector('[name="quantity"]').value,
      barcode: row.querySelector('[name="barcode"]')?.value || '',
      buying_price: form.get('buying_price'),
      selling_price: form.get('selling_price'),
    }));
    try {
      const images = form.getAll('images').filter(image => image instanceof File && image.size);
      if (images.length < 2) throw new Error('Choose at least two product photos.');
      const imagePaths = await Promise.all(images.map(async image => {
        const upload = new FormData();
        upload.append('image', image);
        return (await api('/api/uploads', { method: 'POST', body: upload })).image_path;
      }));
      const result = await api('/api/products', { method: 'POST', body: { name: form.get('name'), description: form.get('description'), category_id: form.get('category_id'), branch_id: form.get('branch_id'), reorder_level: form.get('reorder_level'), image_paths: imagePaths, variants } });
      root.remove();
      const stockMessage = result.notifications?.stock_added_notice ? 'Stock added.' : 'Product saved.';
      toast(stockMessage + notificationWarning(result.notifications), Boolean(result.notifications?.low_stock_email_queued === false || result.notifications?.stock_added_email_queued === false));
      await renderPage();
    } catch (error) { toast(error.message, true); }
  };
}

function variantRow(c) {
  return `<div class="variant-row"><select name="color_id" required>${c.colors.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select><select name="size_id" required>${c.sizes.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select><input name="quantity" type="number" min="0" required placeholder="Qty"><button type="button" class="icon-btn danger-text" data-action="remove-variant" title="Remove row">×</button></div>`;
}

async function editProductDialog(id) {
  const product = state.products.find(p => Number(p.product_id) === Number(id));
  if (!product) return;
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">PRODUCT CATALOG</p><h2>Edit product</h2></div><button class="close-btn" data-action="close-modal">×</button></div>
    <form id="edit-product-form" class="form-stack"><label>Product name<input name="name" required value="${esc(product.name)}"></label><label>Category<select name="category_id">${state.catalog.categories.map(c => `<option value="${c.id}" ${Number(c.id) === Number(product.category_id) ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}</select></label><label>Description<textarea name="description" rows="3">${esc(product.description || '')}</textarea></label><p class="variant-note">Editing variant: <strong>${esc(product.color || 'Any color')} · ${esc(product.size || 'One size')}</strong></p><div class="form-grid"><label>Buying price (TZS)<input name="buying_price" type="number" min="0" step="1" value="${esc(product.buying_price)}" required></label><label>Selling price (TZS)<input name="selling_price" type="number" min="1" step="1" value="${esc(product.selling_price)}" required></label></div><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button type="button" class="btn secondary" id="add-variant">+ Color / size</button><button class="btn primary">Save changes</button></div></form>`);
  root.querySelector('#add-variant').onclick = () => { root.remove(); addVariantDialog(id); };
  root.querySelector('#edit-product-form').onsubmit = async event => {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    form.variant_id = product.variant_id;
    try { await api(`/api/products/${id}`, { method: 'PATCH', body: form }); root.remove(); toast('Changes saved.'); await renderPage(); } catch (error) { toast(error.message, true); }
  };
}

function addVariantDialog(productId) {
  const c = state.catalog;
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">PRODUCT VARIANT</p><h2>Add a color or size</h2></div><button class="close-btn" data-action="close-modal">×</button></div>
    <form id="new-variant-form" class="form-stack"><div class="form-grid"><label>Color<select name="color_id">${c.colors.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></label><label>Size<select name="size_id">${c.sizes.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></label></div><label>Branch<select name="branch_id">${c.branches.map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></label><div class="form-grid"><label>Buying price (TZS)<input name="buying_price" type="number" min="0" step="1" value="0" required></label><label>Selling price (TZS)<input name="selling_price" type="number" min="1" step="1" required></label></div><div class="form-grid"><label>Stock quantity<input name="quantity" type="number" min="0" value="0" required></label><label>Low-stock alert level<input name="reorder_level" type="number" min="0" value="5" required></label></div><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">Add variant</button></div></form>`);
  root.querySelector('#new-variant-form').onsubmit = async event => {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    try {
      const result = await api(`/api/products/${productId}/variants`, { method: 'POST', body: form });
      root.remove();
      const stockMessage = result.notifications?.stock_added_notice ? 'Stock added.' : 'Variant saved.';
      toast(stockMessage + notificationWarning(result.notifications), Boolean(result.notifications?.low_stock_email_queued === false || result.notifications?.stock_added_email_queued === false));
      await renderPage();
    } catch (error) { toast(error.message, true); }
  };
}

function stockDialog(variantId) {
  const product = state.products.find(p => Number(p.variant_id) === Number(variantId));
  const branches = state.catalog.branches;
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">INVENTORY ADJUSTMENT</p><h2>Adjust stock</h2><p class="muted">${esc(product.name)} · ${esc(product.color || '')} ${esc(product.size || '')} · current stock: ${product.quantity}</p></div><button class="close-btn" data-action="close-modal">×</button></div>
    <form id="stock-form" class="form-stack"><label>Branch<select name="branch_id">${branches.map(b => `<option value="${b.id}" ${Number(b.id) === Number(product.branch_id) ? 'selected' : ''}>${esc(b.name)}</option>`).join('')}</select></label><label>Quantity change<input name="quantity_change" type="number" required placeholder="e.g. 10 to add, -2 to remove"></label><label>Reason<input name="reason" required maxlength="255" placeholder="e.g. New stock received"></label><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">Save stock</button></div></form>`);
  root.querySelector('#stock-form').onsubmit = async event => {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    try {
      const result = await api(`/api/stock/${variantId}/adjust`, { method: 'POST', body: form });
      root.remove();
      const added = Number(form.quantity_change) > 0;
      const message = added && result.notifications?.stock_added_notice ? 'Stock added.' : 'Stock updated.';
      toast(message + notificationWarning(result.notifications), Boolean(result.notifications?.low_stock_email_queued === false || result.notifications?.stock_added_email_queued === false));
      await renderPage();
    } catch (error) { toast(error.message, true); }
  };
}

async function sales(target) {
  const first = new Date();
  first.setDate(1);
  const from = target.dataset.from || first.toISOString().slice(0, 10);
  const to = target.dataset.to || new Date().toISOString().slice(0, 10);
  const isManager = state.user.role === 'manager';
  const archived = isManager && target.dataset.archived === 'true';
  const employeeId = isManager ? (target.dataset.employeeId || '') : '';
  const params = new URLSearchParams({ from, to });
  if (employeeId) params.set('employee_id', employeeId);
  if (archived) params.set('archived', '1');
  const [result, staffResult] = await Promise.all([
    api(`/api/sales?${params}`),
    isManager ? api('/api/staff') : Promise.resolve(null),
  ]);
  const employees = (staffResult?.staff || []).filter(person => person.role === 'employee');
  const managerControls = isManager
    ? `<div class="sales-history-actions"><select id="sales-employee-filter" class="filter-select"><option value="">All employees</option>${employees.map(person => `<option value="${person.id}" ${String(person.id) === employeeId ? 'selected' : ''}>${esc(person.full_name)}</option>`).join('')}</select>
       <select id="sales-archive-filter" class="filter-select"><option value="current" ${!archived ? 'selected' : ''}>Current history</option><option value="archived" ${archived ? 'selected' : ''}>Archived history</option></select>
       <button class="btn secondary ${archived ? '' : 'danger-text'}" data-action="${archived ? 'restore-sales-history' : 'archive-sales-history'}">${archived ? 'Restore history' : 'Archive history'}</button>
       ${!archived ? '<button class="btn secondary danger-text" data-action="reset-sales-history">Reset sales</button>' : ''}</div>`
    : '';
  target.innerHTML = `${pageHeading('SALES HISTORY', 'Sales & receipts', isManager ? 'Review receipts or archive all POS history or one employee’s history. Archives keep receipts, reports, and stock unchanged.' : 'Review completed sales and reprint customer receipts.', `${managerControls}<button class="btn secondary" data-action="export-sales">Export CSV</button><button class="btn secondary" data-action="print-report">Print / PDF</button>`)}
    <div class="toolbar date-toolbar"><label>From<input type="date" id="sales-from" value="${from}"></label><label>To<input type="date" id="sales-to" value="${to}"></label><button class="btn secondary" data-action="filter-sales">Filter</button><span class="result-count">${result.sales.length} sales</span></div>
    <div class="section-card table-card"><div class="table-wrap"><table><thead><tr><th>Receipt</th><th>Branch</th><th>Employee</th><th>Date</th><th>Total</th><th>Status</th><th></th></tr></thead><tbody>${result.sales.length ? result.sales.map(s => `<tr><td><strong class="receipt-code">${esc(s.receipt_number)}</strong></td><td>${esc(s.branch_name)}</td><td>${esc(s.employee_name)}</td><td>${dateTime(s.sold_at)}</td><td><strong>${money(s.grand_total)}</strong></td><td><span class="status-pill">${esc(s.status)}</span></td><td><button class="icon-btn" data-action="receipt" data-id="${s.id}" title="View receipt">↗</button></td></tr>`).join('') : `<tr><td colspan="7"><div class="empty-state"><span>▤</span><strong>No sales in this date range</strong></div></td></tr>`}</tbody></table></div></div>`;
  target.querySelector('[data-action="filter-sales"]').onclick = () => { target.dataset.from = target.querySelector('#sales-from').value; target.dataset.to = target.querySelector('#sales-to').value; sales(target); };
  target.querySelector('#sales-employee-filter')?.addEventListener('change', event => { target.dataset.employeeId = event.target.value; sales(target); });
  target.querySelector('#sales-archive-filter')?.addEventListener('change', event => { target.dataset.archived = String(event.target.value === 'archived'); sales(target); });
  target.querySelector('[data-action="export-sales"]').onclick = () => downloadCsv('sales-report.csv', [['Receipt', 'Branch', 'Employee', 'Date', 'Total', 'Status'], ...result.sales.map(item => [item.receipt_number, item.branch_name, item.employee_name, item.sold_at, item.grand_total, item.status])]);
}

async function finance(target) {
  const period = target.dataset.period || 'month';
  const referenceDate = target.dataset.date || storeDate();
  const summary = await api(`/api/finance/summary?period=${encodeURIComponent(period)}&date=${encodeURIComponent(referenceDate)}`);
  const result = await api(`/api/expenses?from=${summary.from}&to=${summary.to}`);
  const cashBranchId = String(target.dataset.cashBranch || state.catalog.branches[0]?.id || '');
  const cashClosing = cashBranchId ? await api(`/api/cash-closing?date=${encodeURIComponent(referenceDate)}&branch_id=${encodeURIComponent(cashBranchId)}`) : null;
  const periodLabels = { week: 'Week', month: 'Month', year: 'Year' };
  const categoryOptions = Object.entries(result.categories).map(([value, label]) => `<option value="${esc(value)}">${esc(label)}</option>`).join('');
  const stat = (label, value, note, icon, tone) => `<article class="stat-card"><div class="stat-top"><span>${label}</span><span class="stat-icon ${tone}">${icon}</span></div><strong>${value}</strong><small>${note}</small></article>`;
  const balanceClass = summary.balance_after_expenses < 0 ? 'negative' : 'positive';
  const trend = summary.trend || [];
  const chartMax = Math.max(...trend.flatMap(month => [Number(month.sales), Number(month.expenses)]), 1);
  const chartPoints = (key) => trend.map((month, index) => {
    const x = 35 + index * (730 / Math.max(trend.length - 1, 1));
    const y = 185 - Number(month[key]) / chartMax * 150;
    return `${x},${y}`;
  }).join(' ');
  const chartLabels = trend.map((month, index) => {
    const x = 35 + index * (730 / Math.max(trend.length - 1, 1));
    return `<text x="${x}" y="210" text-anchor="middle">${esc(month.month)}</text>`;
  }).join('');
  const cashBars = trend.map((month, index) => {
    const cash = Number(month.sales) - Number(month.expenses);
    const cashMax = Math.max(...trend.map(item => Math.abs(Number(item.sales) - Number(item.expenses))), 1);
    const height = Math.max(3, Math.round(Math.abs(cash) / cashMax * 70));
    const y = cash >= 0 ? 86 - height : 86;
    const x = 32 + index * (718 / Math.max(trend.length - 1, 1));
    return `<rect x="${x}" y="${y}" width="18" height="${height}" rx="3" class="${cash >= 0 ? 'cash-positive' : 'cash-negative'}"><title>${esc(month.month)}: ${money(cash)}</title></rect>`;
  }).join('');
  const categoryTotals = (summary.expense_categories || []).map(item => ({
    label: result.categories[item.category] || item.category,
    total: Number(item.total),
  }));
  const categoryMax = Math.max(...categoryTotals.map(item => item.total), 1);
  const categoryBars = categoryTotals.slice(0, 6).map(item => {
    const width = Math.max(5, Math.round(item.total / categoryMax * 100));
    return `<div class="finance-category-row"><div><span>${esc(item.label)}</span><strong>${money(item.total)}</strong></div><span class="finance-category-track"><i style="width:${width}%"></i></span></div>`;
  }).join('');
  const largestCategory = categoryTotals[0];
  target.innerHTML = `${pageHeading('MANAGER FINANCE', 'Sales & expenses', 'Review completed sales revenue and record business expenses across all branches.', '<button class="btn secondary" data-action="export-expenses">Export CSV</button><button class="btn secondary" data-action="print-report">Print / PDF</button><button class="btn secondary danger-text" data-action="reset-expenses">Reset expenses</button>')}
    <div class="toolbar date-toolbar finance-filter">
      <label>Summary period<select id="finance-period"><option value="week" ${period === 'week' ? 'selected' : ''}>Week</option><option value="month" ${period === 'month' ? 'selected' : ''}>Month</option><option value="year" ${period === 'year' ? 'selected' : ''}>Year</option></select></label>
      <label>Reference date<input type="date" id="finance-date" value="${esc(summary.reference_date)}"></label>
      <button class="btn secondary" data-action="finance-filter">View summary</button>
      <span class="result-count">${esc(summary.from)} to ${esc(summary.to)}</span>
    </div>
    <div class="stat-grid finance-stats">
      ${stat('Sales revenue', financeMoney(summary.sales.revenue), `${summary.sales.count} completed sales · ${periodLabels[period]}`, '↗', 'mint')}
      ${stat('Gross profit', financeMoney(summary.gross_profit), `After cost of goods ${financeMoney(summary.cost_of_goods)}`, '↗', 'blue')}
      ${stat('Recorded expenses', financeMoney(summary.expenses.total), `${summary.expenses.count} active expenses`, '−', 'orange')}
      ${stat('Balance after expenses', `<span class="${balanceClass}">${financeMoney(summary.balance_after_expenses)}</span>`, 'Sales revenue minus recorded expenses', '=', 'blue')}
      ${stat('Business scope', 'All branches', 'Includes branch and shared expenses', '⌖', 'purple')}
    </div>
    <div class="finance-dashboard-grid">
      <section class="section-card finance-trend-card">
        <div class="section-head"><div><h2>Revenue & expenses over time</h2><p>12-month trend</p></div><div class="finance-chart-key"><span><i class="sales-dot"></i>Sales</span><span><i class="expense-dot"></i>Expenses</span></div></div>
        <div class="finance-line-chart">
          <svg viewBox="0 0 800 220" role="img" aria-label="Revenue and expense trend">
            <g class="finance-grid-lines"><line x1="35" y1="35" x2="765" y2="35"/><line x1="35" y1="85" x2="765" y2="85"/><line x1="35" y1="135" x2="765" y2="135"/><line x1="35" y1="185" x2="765" y2="185"/></g>
            <polyline class="finance-sales-line" points="${chartPoints('sales')}"/>
            <polyline class="finance-expense-line" points="${chartPoints('expenses')}"/>
            ${chartLabels}
          </svg>
        </div>
      </section>
      <section class="section-card finance-cash-card">
        <div class="section-head"><div><h2>Net cash</h2><p>Sales minus expenses</p></div></div>
        <strong class="${balanceClass} finance-cash-value">${financeMoney(summary.balance_after_expenses)}</strong>
        <div class="finance-cash-chart"><svg viewBox="0 0 800 180" role="img" aria-label="Net cash flow"><line x1="20" y1="86" x2="780" y2="86" class="finance-zero-line"/>${cashBars}${trend.map((month, index) => `<text x="${32 + index * (718 / Math.max(trend.length - 1, 1))}" y="165" text-anchor="middle">${esc(month.month)}</text>`).join('')}</svg></div>
      </section>
      <section class="section-card finance-category-card">
        <div class="section-head"><div><h2>Expenses by category</h2><p>Active entries in this period</p></div></div>
        ${categoryBars || '<div class="empty-state"><strong>No expense categories</strong></div>'}
      </section>
      <section class="section-card finance-category-highlight">
        <small>Largest expense category</small>
        <strong>${largestCategory ? esc(largestCategory.label) : 'No expenses'}</strong>
        <span>${largestCategory ? money(largestCategory.total) : money(0)}</span>
      </section>
    </div>
    <p class="finance-note">This balance is not net profit: it does not deduct inventory cost, taxes, loans, or expenses that have not been recorded. Voided and refunded sales are excluded.</p>
    <section class="section-card finance-entry">
      <div class="section-head"><div><h2>Daily cash closing</h2><p>Compare cash sales with the money counted at the branch.</p></div></div>
      <form id="cash-closing-form" class="expense-form">
        <label>Branch<select name="branch_id">${state.catalog.branches.map(branch => `<option value="${branch.id}" ${String(branch.id) === cashBranchId ? 'selected' : ''}>${esc(branch.name)}</option>`).join('')}</select></label>
        <label>Date<input name="date" type="date" required value="${esc(referenceDate)}"></label>
        <label>Opening cash<input name="opening_cash" type="number" min="0" step="0.01" required value="${cashClosing?.closing ? esc(cashClosing.closing.opening_cash || 0) : '0'}"></label>
        <label>Expected cash<input value="${financeMoney(cashClosing?.expected_cash || 0)}" readonly></label>
        <label>Counted cash<input name="counted_cash" type="number" min="0" step="0.01" required value="${cashClosing?.closing ? esc(cashClosing.closing.counted_cash) : ''}" placeholder="Amount counted"></label>
        <label class="expense-description">Notes<input name="notes" maxlength="500" placeholder="Short explanation for any difference"></label>
        <div class="expense-submit"><button class="btn primary" type="submit">Save cash closing</button></div>
      </form>
    </section>
    <section class="section-card finance-entry">
      <div class="section-head"><div><h2>Record an expense</h2><p>Include the pay period or other details in the description for easier review.</p></div></div>
      <form id="expense-form" class="expense-form">
        <label>Category<select name="category" required>${categoryOptions}</select></label>
        <label>Amount (TZS)<input name="amount" type="number" min="0.01" step="0.01" required placeholder="e.g. 250000"></label>
        <label>Date<input name="expense_date" type="date" required value="${esc(summary.reference_date)}"></label>
        <label>Branch<select name="branch_id"><option value="">General / shared</option>${state.catalog.branches.map(branch => `<option value="${branch.id}">${esc(branch.name)}</option>`).join('')}</select></label>
        <label class="expense-description">Description<input name="description" type="text" required maxlength="255" placeholder="e.g. November staff salaries"></label>
        <div class="expense-submit"><button class="btn primary" type="submit">Save expense</button></div>
      </form>
    </section>
    <section class="section-card finance-ledger">
      <div class="section-head"><div><h2>Expense ledger</h2><p>Entries for ${esc(summary.from)} to ${esc(summary.to)} · voided entries stay visible for audit.</p></div><span class="result-count">${result.expenses.length}${result.has_more ? '+' : ''} entries</span></div>
      ${result.has_more ? '<p class="finance-note">Showing the latest 200 entries. Choose a shorter date range to view older expenses.</p>' : ''}
      <div class="table-wrap"><table><thead><tr><th>Date</th><th>Category</th><th>Description</th><th>Branch</th><th>Amount</th><th>Entered by</th><th>Status</th><th></th></tr></thead><tbody>
      ${result.expenses.length ? result.expenses.map(expense => {
        const voided = Number(expense.is_voided) === 1;
        return `<tr><td>${esc(expense.expense_date)}</td><td>${esc(result.categories[expense.category] || expense.category)}</td><td>${esc(expense.description)}</td><td>${esc(expense.branch_name || 'General / shared')}</td><td><strong>${financeMoney(expense.amount)}</strong></td><td>${esc(expense.created_by_name || '—')}${voided && expense.voided_by_name ? `<small class="table-sub">Voided by ${esc(expense.voided_by_name)}</small>` : ''}</td><td><span class="status-pill ${voided ? 'expense-voided' : ''}">${voided ? 'Voided' : 'Recorded'}</span></td><td>${voided ? '' : `<button class="btn secondary small danger-text" data-action="void-expense" data-id="${expense.id}">Void</button>`}</td></tr>`;
      }).join('') : '<tr><td colspan="8"><div class="empty-state"><span>−</span><strong>No expenses recorded for this period</strong></div></td></tr>'}
      </tbody></table></div>
    </section>`;

  target.querySelector('[data-action="finance-filter"]').onclick = () => {
    const date = target.querySelector('#finance-date').value;
    if (!date) {
      toast('Choose a reference date for the summary.', true);
      return;
    }
    target.dataset.period = target.querySelector('#finance-period').value;
    target.dataset.date = date;
    finance(target);
  };
  target.querySelector('#expense-form').onsubmit = async event => {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    try {
      await api('/api/expenses', { method: 'POST', body: form });
      toast('Expense recorded.');
      await finance(target);
    } catch (error) { toast(error.message, true); }
  };
  target.querySelector('#cash-closing-form').onsubmit = async event => {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    try {
      const result = await api('/api/cash-closing', { method: 'POST', body: form });
      toast(`Cash closing saved. Variance: ${financeMoney(result.variance)}.`);
      target.dataset.cashBranch = form.branch_id;
      target.dataset.date = form.date;
      await finance(target);
    } catch (error) { toast(error.message, true); }
  };
  target.querySelector('[data-action="reset-expenses"]').onclick = async () => {
    const confirmation = prompt('This permanently deletes all expense records. Type RESET to continue:');
    if (confirmation !== 'RESET') return;
    try {
      const result = await api('/api/expenses/reset', { method: 'POST', body: { confirmation } });
      toast(`${result.deleted_count} expense records permanently deleted.`);
      await finance(target);
    } catch (error) { toast(error.message, true); }
  };
  target.querySelector('[data-action="export-expenses"]').onclick = () => downloadCsv('expenses-report.csv', [['Date', 'Category', 'Description', 'Branch', 'Amount', 'Status'], ...result.expenses.map(item => [item.expense_date, result.categories[item.category] || item.category, item.description, item.branch_name || 'General / shared', item.amount, Number(item.is_voided) ? 'Voided' : 'Recorded'])]);
}

async function managerOrders(target) {
  const status = target.dataset.orderStatus || 'pending';
  const result = await api(`/api/orders?status=${status}`);
  target.innerHTML = `${pageHeading('ONLINE SHOP', 'Customer orders', 'Review web orders, contact customers on WhatsApp, and record a sale after payment is confirmed.', `<select id="order-status-filter" class="filter-select"><option value="pending" ${status === 'pending' ? 'selected' : ''}>Pending orders</option><option value="all" ${status === 'all' ? 'selected' : ''}>All orders</option></select><button class="btn secondary" data-action="refresh-orders">Refresh</button>`)}
    ${result.has_more ? '<p class="finance-note">Showing the latest 100 orders.</p>' : ''}
    <div class="manager-order-list">${result.orders.length ? result.orders.map(order => {
      const isPending = order.status === 'pending';
      const phone = String(order.customer_phone || '').replace(/\D/g, '');
      const itemRows = order.items.map(item => `<tr><td><strong>${esc(item.product_name_snapshot)}</strong><small class="table-sub">${esc(item.color_snapshot || '')} ${esc(item.size_snapshot || '')} · SKU ${esc(item.sku_snapshot)}</small></td><td>${Number(item.quantity)}</td><td>${money(item.unit_price)}</td><td><strong>${money(item.line_total)}</strong></td></tr>`).join('');
      const emailStatus = order.email_status === 'sent' ? 'Order email sent' : 'Order email queued / pending';
      return `<article class="manager-order-card"><div class="manager-order-head"><div><p class="eyebrow">${esc(order.order_number)}</p><h2>${esc(order.customer_name)} <small>@${esc(order.username)}</small></h2><p class="muted">${esc(order.branch_name)} · Placed ${dateTime(order.created_at)}</p></div><span class="status-pill shop-order-status ${esc(order.status)}">${esc(order.status)}</span></div>
        <div class="manager-order-contact"><span><strong>WhatsApp:</strong> ${esc(order.customer_phone)}</span><a class="btn secondary small" href="https://wa.me/${encodeURIComponent(phone)}" target="_blank" rel="noopener noreferrer">Message customer ↗</a><span>${esc(emailStatus)}</span></div>
        <div class="table-wrap"><table><thead><tr><th>Product</th><th>Qty</th><th>Unit price</th><th>Total</th></tr></thead><tbody>${itemRows}</tbody></table></div>
        <div class="manager-order-footer"><div><small>${isPending ? `Stock held until ${dateTime(order.expires_at)}` : `Processed ${dateTime(order.processed_at)}${order.processed_by_name ? ` by ${esc(order.processed_by_name)}` : ''}`}</small><strong>Order total: ${money(order.grand_total)}</strong></div>
        ${isPending ? `<div class="manager-order-actions"><label>Payment method<select data-order-payment="${order.id}"><option value="mobile_money">Mobile money</option><option value="cash">Cash</option><option value="bank">Bank transfer</option><option value="card">Card</option><option value="other">Other</option></select></label><label>Reference (optional)<input data-order-reference="${order.id}" maxlength="120" placeholder="Transaction / payment reference"></label><button class="btn primary" data-action="complete-order" data-id="${order.id}">Confirm paid & complete sale</button><button class="btn secondary danger-text" data-action="reject-order" data-id="${order.id}">Reject order</button></div>` : order.sale_id ? `<button class="btn secondary small" data-action="receipt" data-id="${order.sale_id}">View sale receipt</button>` : ''}
        </div></article>`;
    }).join('') : '<div class="empty-state section-card"><span>▧</span><strong>No customer orders found</strong><p>New online orders will appear here.</p></div>'}</div>`;
  target.querySelector('#order-status-filter').onchange = event => {
    target.dataset.orderStatus = event.target.value;
    managerOrders(target);
  };
}

async function managerSettings(target) {
  const [{ settings }, backupResult] = await Promise.all([api('/api/settings'), api('/api/backups')]);
  target.innerHTML = `${pageHeading('MANAGER SETTINGS', 'System settings', 'Manage notification delivery and customize the internal management system.')}
    <section class="section-card settings-card"><div class="section-head"><div><h2>Branding</h2><p>Customize the internal system and public Shop separately.</p></div></div><form id="branding-form" class="form-stack settings-form"><div class="branding-grid"><div><label>System name<input name="system_name" required maxlength="120" value="${esc(settings.system_name || '')}"></label><div class="branding-preview"><img src="${esc(settings.system_logo_path)}" alt="Current system logo"><span>Current system logo</span></div><label>New system logo<input name="system_logo" type="file" accept="image/jpeg,image/png,image/webp"><small class="muted">JPG, PNG, or WebP · maximum 4 MB</small></label></div><div><label>Public Shop name<input name="shop_name" required maxlength="120" value="${esc(settings.shop_name || '')}"></label><div class="branding-preview"><img src="${esc(settings.shop_logo_path)}" alt="Current Shop logo"><span>Current Shop logo</span></div><label>New Shop logo<input name="shop_logo" type="file" accept="image/jpeg,image/png,image/webp"><small class="muted">JPG, PNG, or WebP · maximum 4 MB</small></label></div></div><input type="hidden" name="system_logo_path" value="${esc(settings.system_logo_path)}"><input type="hidden" name="shop_logo_path" value="${esc(settings.shop_logo_path)}"><button class="btn primary">Save branding</button></form></section>
    <section class="section-card settings-card"><div class="section-head"><div><h2>Notification settings</h2><p>Choose which manager notifications are sent and where email alerts go.</p></div></div><form id="notification-settings-form" class="notification-form settings-form"><label class="notification-email">Manager notification email<input name="manager_notification_email" type="email" required maxlength="190" value="${esc(settings.manager_notification_email)}"></label><label class="notification-email">Sender name<input name="mail_sender_name" type="text" required maxlength="120" value="${esc(settings.mail_sender_name || 'International Trend Unisex')}"></label><label class="notification-email">Gmail App Password<input name="smtp_app_password" type="password" autocomplete="new-password" maxlength="128" placeholder="${settings.smtp_password_configured ? 'Configured — leave blank to keep current password' : 'Enter a new Google App Password'}"><small class="muted">${settings.smtp_password_configured ? 'Password is saved securely and never shown.' : 'Password is encrypted before saving.'}</small></label><label class="notification-toggle"><input name="sale_receipt_email_enabled" type="checkbox" ${settings.sale_receipt_email_enabled ? 'checked' : ''}><span>Email each completed sale receipt</span></label><label class="notification-toggle"><input name="stock_added_notice_enabled" type="checkbox" ${settings.stock_added_notice_enabled ? 'checked' : ''}><span>Show a message when stock is added</span></label><label class="notification-toggle"><input name="stock_added_email_enabled" type="checkbox" ${settings.stock_added_email_enabled ? 'checked' : ''}><span>Email the manager when stock is restocked</span></label><label class="notification-toggle"><input name="low_stock_email_enabled" type="checkbox" ${settings.low_stock_email_enabled ? 'checked' : ''}><span>Email a low-stock alert</span></label><div class="notification-actions"><button class="btn primary">Save notification settings</button><button class="btn secondary" type="button" data-action="test-email">Send test email</button></div></form></section>
    <section class="section-card backup-card settings-card"><div class="section-head"><div><h2>Database backups</h2><p>${backupResult.backups[0] ? `Last backup: ${dateTime(backupResult.backups[0].modified_at)}` : 'No backups found'}</p></div><button class="btn primary" data-action="create-backup">Create backup</button></div><div class="table-wrap"><table><thead><tr><th>Backup file</th><th>Size</th><th>Created</th><th></th></tr></thead><tbody>${backupResult.backups.slice(0, 10).map(file => `<tr><td>${esc(file.name)}</td><td>${Math.round(Number(file.size || 0) / 1024)} KB</td><td>${dateTime(file.modified_at)}</td><td><a class="text-btn" href="${esc(file.download_url)}">Download</a></td></tr>`).join('') || '<tr><td colspan="4"><div class="empty-state">No backups found.</div></td></tr>'}</tbody></table></div></section>`;
  target.querySelector('#branding-form').onsubmit = async event => { event.preventDefault(); const form = event.currentTarget; const data = Object.fromEntries(new FormData(form)); try { for (const [field, kind] of [['system_logo', 'system'], ['shop_logo', 'shop']]) { const file = form[field].files[0]; if (file?.size) { const upload = new FormData(); upload.append('image', file); upload.append('kind', kind); data[`${kind}_logo_path`] = (await api('/api/uploads/system-logo', { method: 'POST', body: upload })).image_path; } delete data[field]; } await api('/api/settings', { method: 'POST', body: { ...data, manager_notification_email: settings.manager_notification_email, mail_sender_name: settings.mail_sender_name, sale_receipt_email_enabled: settings.sale_receipt_email_enabled, stock_added_notice_enabled: settings.stock_added_notice_enabled, stock_added_email_enabled: settings.stock_added_email_enabled, low_stock_email_enabled: settings.low_stock_email_enabled } }); state.branding = { system_name: data.system_name, system_logo_path: data.system_logo_path }; state.shop.branding = { name: data.shop_name, logo_path: data.shop_logo_path }; toast('Branding saved.'); renderShell(); await renderPage(); } catch (error) { toast(error.message, true); } };
  target.querySelector('#notification-settings-form').onsubmit = async event => { event.preventDefault(); const values = new FormData(event.currentTarget); try { await api('/api/settings', { method: 'POST', body: { system_name: settings.system_name, system_logo_path: settings.system_logo_path, manager_notification_email: values.get('manager_notification_email'), mail_sender_name: values.get('mail_sender_name'), smtp_app_password: values.get('smtp_app_password'), sale_receipt_email_enabled: values.has('sale_receipt_email_enabled'), stock_added_notice_enabled: values.has('stock_added_notice_enabled'), stock_added_email_enabled: values.has('stock_added_email_enabled'), low_stock_email_enabled: values.has('low_stock_email_enabled') } }); toast('Notification settings saved.'); } catch (error) { toast(error.message, true); } };
  target.querySelector('[data-action="test-email"]').onclick = async event => { event.target.disabled = true; try { await api('/api/settings/test-email', { method: 'POST', body: {} }); toast('Test email accepted by Gmail.'); } catch (error) { toast(error.message, true); } finally { event.target.disabled = false; } };
  target.querySelector('[data-action="create-backup"]').onclick = async event => { event.target.disabled = true; try { await api('/api/backups/create', { method: 'POST', body: {} }); toast('Backup created successfully.'); await managerSettings(target); } catch (error) { toast(error.message, true); event.target.disabled = false; } };
}

async function showReceipt(id, returnToPos = false) {
  try {
    const { sale } = await api(`/api/sales/${id}`);
    const refundButton = state.user?.role === 'manager' && sale.status === 'completed' ? '<button class="btn secondary danger-text" data-action="refund-sale">Return sale</button>' : '';
    const root = modal(`<div class="receipt-toolbar"><button class="btn secondary" data-action="${returnToPos ? 'cancel-receipt' : 'close-modal'}">${returnToPos ? 'Cancel' : 'Close'}</button>${refundButton}<button class="btn primary" data-action="print-receipt">Print receipt</button></div>
      <article class="receipt"><img class="receipt-logo" src="/assets/shop-symbol.png" alt="International Trend Unisex logo"><h2>INTERNATIONAL TREND UNISEX</h2><p>${esc(sale.branch_name)}${sale.branch_address ? `<br>${esc(sale.branch_address)}` : ''}${sale.branch_phone ? `<br>${esc(sale.branch_phone)}` : ''}</p>
      <div class="receipt-divider"></div><div class="receipt-meta"><span>Receipt</span><strong>${esc(sale.receipt_number)}</strong><span>Date</span><strong>${dateTime(sale.sold_at)}</strong><span>Served by</span><strong>${esc(sale.employee_name)}</strong>${sale.customer_name ? `<span>Customer</span><strong>${esc(sale.customer_name)}</strong>` : ''}${sale.customer_phone ? `<span>Phone</span><strong>${esc(sale.customer_phone)}</strong>` : ''}</div><div class="receipt-divider"></div>
      <div class="receipt-lines">${sale.items.map(item => `<div><span>${esc(item.name)}<small>${esc(item.color || '')} ${esc(item.size || '')} · ${item.quantity} × ${money(item.unit_price)}${Number(item.listed_unit_price) !== Number(item.unit_price) ? ` · List ${money(item.listed_unit_price)}` : ''}</small></span><strong>${money(item.line_total)}</strong></div>`).join('')}</div>
      <div class="receipt-divider"></div><div class="receipt-total"><span>Subtotal</span><strong>${money(sale.subtotal)}</strong><span>Discount</span><strong>${money(sale.discount_total)}</strong><span>TOTAL</span><strong>${money(sale.grand_total)}</strong></div><p class="receipt-payment">Payment: ${esc(sale.payments?.[0]?.method || 'cash')}</p><p class="receipt-thanks">Thank you for shopping with us!</p></article>`);
    root.querySelector('[data-action="print-receipt"]').onclick = () => window.print();
    root.querySelector('[data-action="refund-sale"]')?.addEventListener('click', async () => {
      const reason = prompt('Reason for returning this sale:');
      if (!reason?.trim()) return;
      if (!confirm('Return all items from this receipt and add them back to stock?')) return;
      try {
        const result = await api(`/api/sales/${id}/refund`, { method: 'POST', body: { reason: reason.trim(), refund_method: 'none' } });
        root.remove();
        toast(`Return ${result.return_number} recorded · ${money(result.refund_amount)} stock restored.`);
        if (state.page === 'sales') await sales(document.querySelector('#page-content'));
      } catch (error) { toast(error.message, true); }
    });
  } catch (error) { toast(error.message, true); }
}

async function showCustomerReceipts(phone) {
  try {
    const result = await api(`/api/customer-phones/sales?phone=${encodeURIComponent(phone)}`);
    const rows = result.sales.map(sale => `<tr><td><strong class="receipt-code">${esc(sale.receipt_number)}</strong></td><td>${esc(sale.branch_name)}</td><td>${esc(sale.employee_name)}</td><td>${dateTime(sale.sold_at)}</td><td><strong>${money(sale.grand_total)}</strong></td><td><span class="status-pill">${sale.archived_at ? 'Archived' : esc(sale.status)}</span></td><td><button class="icon-btn" data-action="receipt" data-id="${sale.id}" title="View receipt">↗</button></td></tr>`).join('');
    modal(`<div class="modal-head"><div><p class="eyebrow">CUSTOMER RECEIPTS</p><h2>${esc(phone)}</h2><p class="muted">POS receipts associated with this phone number.</p></div><button class="close-btn" data-action="close-modal" aria-label="Close receipts">×</button></div>
      <div class="table-wrap"><table><thead><tr><th>Receipt</th><th>Branch</th><th>Employee</th><th>Date</th><th>Total</th><th>Status</th><th></th></tr></thead><tbody>${rows || '<tr><td colspan="7"><div class="empty-state"><strong>No receipts found</strong></div></td></tr>'}</tbody></table></div>`);
  } catch (error) {
    toast(error.message, true);
  }
}

async function staff(target) {
  const [result, targetResult] = await Promise.all([api('/api/staff'), api(`/api/staff/targets?month=${encodeURIComponent(storeDate())}`)]);
  const targets = new Map((targetResult.targets || []).map(item => [String(item.user_id), item]));
  target.innerHTML = `${pageHeading('TEAM MANAGEMENT', 'Staff', 'Create individual staff accounts and manage their access.', '<button class="btn primary" data-action="new-staff">+ Add staff member</button>')}
    <div class="section-card table-card"><div class="table-wrap"><table><thead><tr><th>Staff member</th><th>Username</th><th>Branch</th><th>Role</th><th>Revenue target</th><th>Discount limit</th><th>Status</th><th>Actions</th></tr></thead><tbody>${result.staff.map(s => { const t = targets.get(String(s.id)); return `<tr><td><div class="product-cell">${avatarMarkup(s, 'avatar small-avatar')}<div><strong>${esc(s.full_name)}</strong><small>${esc(s.phone || s.email || '—')}</small></div></div></td><td>${esc(s.username)}</td><td>${esc(s.branch_name || 'Not assigned')}</td><td><span class="status-pill">${s.role === 'manager' ? 'Manager' : 'Employee'}</span></td><td>${s.role === 'employee' ? `<span>${t ? money(t.revenue_target) : 'Not set'}<small class="table-sub">${t ? `${t.commission_percent}% commission` : ''}</small></span><button class="btn secondary small" data-action="set-target" data-id="${s.id}">Set</button>` : '—'}</td><td>${s.discount_limit_percent}%</td><td><span class="stock-pill ${Number(s.is_active) ? 'good' : 'low'}">${Number(s.is_active) ? 'Active' : 'Inactive'}</span></td><td><div class="table-actions"><button class="icon-btn" data-action="edit-staff" data-id="${s.id}" title="Edit">✎</button>${Number(s.id) !== Number(state.user.id) ? `<button class="icon-btn danger-text" data-action="deactivate-staff" data-id="${s.id}" data-active="${s.is_active}" title="${Number(s.is_active) ? 'Deactivate account' : 'Activate account'}">${Number(s.is_active) ? '×' : '↻'}</button>` : ''}</div></td></tr>`; }).join('')}</tbody></table></div></div>`;
  target.querySelector('[data-action="new-staff"]').onclick = () => staffDialog();
  target.querySelectorAll('[data-action="set-target"]').forEach(el => el.onclick = () => targetDialog(result.staff.find(person => String(person.id) === String(el.dataset.id)), target));
  target.querySelectorAll('[data-action="edit-staff"]').forEach(el => el.onclick = () => staffDialog(result.staff.find(s => Number(s.id) === Number(el.dataset.id))));
  target.querySelectorAll('[data-action="deactivate-staff"]').forEach(el => el.onclick = async () => {
    const active = Number(el.dataset.active) === 1;
    if (active && !confirm('Deactivate this account? The employee will no longer be able to sign in.')) return;
    try { await api(`/api/staff/${el.dataset.id}`, { method: active ? 'DELETE' : 'PATCH', ...(active ? {} : { body: { is_active: true } }) }); toast(active ? 'Account deactivated.' : 'Account activated.'); await staff(target); } catch (error) { toast(error.message, true); }
  });
}

function staffDialog(person = null) {
  const p = person || {};
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">TEAM MANAGEMENT</p><h2>${person ? 'Edit account' : 'Add staff member'}</h2></div><button class="close-btn" data-action="close-modal">×</button></div>
    <form id="staff-form" class="form-stack"><label>Full name<input name="full_name" required value="${esc(p.full_name || '')}"></label>
      <div class="form-grid"><label>Username${person ? '<small class="muted">Cannot be changed</small>' : ''}<input name="username" ${person ? 'disabled' : 'required'} value="${esc(p.username || '')}"></label><label>${person ? 'New password (optional)' : 'Password'}<input name="password" type="password" ${person ? '' : 'required minlength="10"'} placeholder="${person ? 'Leave blank to keep current password' : 'At least 10 characters'}"></label></div>
      <div class="form-grid"><label>Branch<select name="branch_id" required>${state.catalog.branches.map(b => `<option value="${b.id}" ${Number(p.branch_id) === Number(b.id) ? 'selected' : ''}>${esc(b.name)}</option>`).join('')}</select></label><label>Role<select name="role"><option value="employee" ${p.role !== 'manager' ? 'selected' : ''}>Employee</option><option value="manager" ${p.role === 'manager' ? 'selected' : ''}>Manager</option></select></label></div>
      <div class="form-grid"><label>Phone<input name="phone" value="${esc(p.phone || '')}"></label><label>Email<input name="email" type="email" value="${esc(p.email || '')}"></label></div><label>Discount limit (%)<input name="discount_limit_percent" type="number" min="0" max="100" step="0.5" value="${esc(p.discount_limit_percent || 0)}"><small class="muted">Also controls the minimum selling price staff may enter at the POS.</small></label>
      <fieldset><legend>Employee permissions</legend><div class="permission-grid">${[['sales','Sales'],['stock_view','View stock'],['stock_adjust','Adjust stock'],['stock_transfer','Stock transfers'],['returns','Returns'],['cash_close','Cash closing'],['reports','Reports']].map(([value,label]) => `<label class="notification-toggle"><input type="checkbox" name="permissions" value="${value}" ${(p.permissions || []).includes(value) || p.role === 'manager' ? 'checked' : ''}><span>${label}</span></label>`).join('')}</div><small class="muted">Managers always retain full access.</small></fieldset>
      <label>Profile picture (optional)<input name="profile_picture" type="file" accept="image/jpeg,image/png,image/webp"><small class="muted">JPG, PNG, or WebP · maximum 4 MB</small></label>
      ${person?.profile_picture_path ? `<label class="notification-toggle"><input name="remove_profile_picture" type="checkbox"><span>Remove current profile picture</span></label>` : ''}
      <div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">${person ? 'Save changes' : 'Create account'}</button></div></form>`);
  root.querySelector('#staff-form').onsubmit = async event => {
    event.preventDefault();
    const formData = new FormData(event.currentTarget);
    const form = Object.fromEntries(formData);
    form.permissions = formData.getAll('permissions');
    const picture = form.profile_picture;
    delete form.profile_picture;
    const removePicture = formData.has('remove_profile_picture');
    delete form.remove_profile_picture;
    try {
      if (picture instanceof File && picture.size) {
        const upload = new FormData();
        upload.append('image', picture);
        form.profile_picture_path = (await api('/api/uploads/profile-picture', { method: 'POST', body: upload })).image_path;
      } else if (removePicture) form.profile_picture_path = '';
      await api(person ? `/api/staff/${person.id}` : '/api/staff', { method: person ? 'PATCH' : 'POST', body: form });
      if (person && Number(person.id) === Number(state.user.id) && Object.hasOwn(form, 'profile_picture_path')) {
        state.user.profile_picture_path = form.profile_picture_path || null;
        renderShell();
      }
      root.remove(); toast(person ? 'Changes saved.' : 'Account created.'); await renderPage();
    } catch (error) { toast(error.message, true); }
  };
}

function targetDialog(person, target) {
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">PERFORMANCE MANAGEMENT</p><h2>Set monthly revenue target</h2></div><button class="close-btn" data-action="close-modal">×</button></div><form id="target-form" class="form-stack"><p class="muted">Employee: <strong>${esc(person?.full_name || '')}</strong></p><div class="form-grid"><label>Month<input name="target_month" type="month" required value="${storeDate().slice(0, 7)}"></label><label>Revenue target (TZS)<input name="revenue_target" type="number" min="0" step="1000" required></label></div><label>Commission (%)<input name="commission_percent" type="number" min="0" max="100" step="0.5" value="0"></label><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">Save target</button></div></form>`);
  root.querySelector('#target-form').onsubmit = async event => { event.preventDefault(); const form = Object.fromEntries(new FormData(event.currentTarget)); form.target_month = `${form.target_month}-01`; form.user_id = person.id; form.branch_id = person.branch_id; try { await api('/api/staff/targets', { method: 'POST', body: form }); root.remove(); toast('Employee target saved.'); await staff(target); } catch (error) { toast(error.message, true); } };
}

async function operations(target) {
  const result = await api('/api/operations');
  const today = new Date().toISOString().slice(0, 10);
  const todayAttendance = result.attendance.find(item => item.work_date === today && Number(item.user_id) === Number(state.user.id));
  const clockAction = !todayAttendance?.clock_in ? '<button class="btn primary" data-action="clock-in">Clock in</button>' : !todayAttendance.clock_out ? '<button class="btn secondary" data-action="clock-out">Clock out</button>' : '<span class="status-pill">Shift complete</span>';
  const leaveRows = result.leave_requests.map(item => `<tr><td>${esc(item.full_name)}</td><td>${esc(item.start_date)} → ${esc(item.end_date)}</td><td>${esc(item.reason)}</td><td><span class="status-pill">${esc(item.status)}</span></td><td>${state.user.role === 'manager' && item.status === 'pending' ? `<button class="btn secondary small" data-action="leave-review" data-id="${item.id}" data-status="approved">Approve</button> <button class="btn secondary small danger-text" data-action="leave-review" data-id="${item.id}" data-status="rejected">Reject</button>` : esc(item.reviewer_name || '')}</td></tr>`).join('');
  const attendanceRows = result.attendance.map(item => `<tr><td>${esc(item.full_name)}</td><td>${esc(item.work_date)}</td><td>${item.clock_in ? dateTime(item.clock_in) : '—'}</td><td>${item.clock_out ? dateTime(item.clock_out) : '—'}</td><td>${esc(item.status)}</td><td>${state.user.role === 'manager' && item.clock_out ? `<button class="btn secondary small" data-action="reopen-attendance" data-user-id="${item.user_id}" data-date="${item.work_date}">Reopen shift</button>` : ''}</td></tr>`).join('');
  const shiftRows = result.shifts.map(item => `<tr><td>${esc(item.full_name)}</td><td>${esc(item.shift_date)}</td><td>${esc(item.start_time)} – ${esc(item.end_time)}</td><td>${esc(item.branch_name)}</td><td><span class="status-pill">${esc(item.status)}</span></td></tr>`).join('');
  target.innerHTML = `${pageHeading('STAFF OPERATIONS', 'Attendance, shifts & leave', 'Control daily staff operations and keep a clear record of attendance.', `${clockAction} <button class="btn secondary" data-action="new-leave">Request leave</button>${state.user.role === 'manager' ? ' <button class="btn primary" data-action="new-shift">Schedule shift</button>' : ''}`)}
    <div class="dashboard-chart-grid"><section class="section-card table-card"><div class="section-head"><div><h2>Attendance</h2><p>Current attendance records</p></div></div><div class="table-wrap"><table><thead><tr><th>Employee</th><th>Date</th><th>Clock in</th><th>Clock out</th><th>Status</th><th>Action</th></tr></thead><tbody>${attendanceRows || '<tr><td colspan="6"><div class="empty-state">No attendance records</div></td></tr>'}</tbody></table></div></section>
    <section class="section-card table-card"><div class="section-head"><div><h2>Shifts</h2><p>Scheduled staff shifts</p></div></div><div class="table-wrap"><table><thead><tr><th>Employee</th><th>Date</th><th>Time</th><th>Branch</th><th>Status</th></tr></thead><tbody>${shiftRows || '<tr><td colspan="5"><div class="empty-state">No shifts scheduled</div></td></tr>'}</tbody></table></div></section></div>
    <section class="section-card table-card"><div class="section-head"><div><h2>Leave requests</h2><p>Review and track staff leave</p></div></div><div class="table-wrap"><table><thead><tr><th>Employee</th><th>Dates</th><th>Reason</th><th>Status</th><th>Action</th></tr></thead><tbody>${leaveRows || '<tr><td colspan="5"><div class="empty-state">No leave requests</div></td></tr>'}</tbody></table></div></section>`;
  target.querySelector('[data-action="clock-in"]')?.addEventListener('click', async () => { await api('/api/attendance/clock-in', { method: 'POST', body: {} }); toast('Clocked in successfully.'); await operations(target); });
  target.querySelector('[data-action="clock-out"]')?.addEventListener('click', async () => { await api('/api/attendance/clock-out', { method: 'POST', body: {} }); toast('Clocked out successfully.'); await operations(target); });
  target.querySelector('[data-action="new-leave"]')?.addEventListener('click', () => leaveDialog(target));
  target.querySelector('[data-action="new-shift"]')?.addEventListener('click', () => shiftDialog(target));
  target.querySelectorAll('[data-action="leave-review"]').forEach(button => button.addEventListener('click', async () => { await api(`/api/leave-requests/${button.dataset.id}`, { method: 'PATCH', body: { status: button.dataset.status } }); toast('Leave request updated.'); await operations(target); }));
  target.querySelectorAll('[data-action="reopen-attendance"]').forEach(button => button.addEventListener('click', async () => { if (!confirm('Reopen this employee shift so they can clock in again today?')) return; await api('/api/attendance/reopen', { method: 'POST', body: { user_id: button.dataset.userId, date: button.dataset.date } }); toast('Shift reopened.'); await operations(target); }));
}

function leaveDialog(target) {
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">STAFF OPERATIONS</p><h2>Request leave</h2></div><button class="close-btn" data-action="close-modal">×</button></div><form id="leave-form" class="form-stack"><div class="form-grid"><label>Start date<input name="start_date" type="date" required></label><label>End date<input name="end_date" type="date" required></label></div><label>Reason<textarea name="reason" required maxlength="500"></textarea></label><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">Submit request</button></div></form>`);
  root.querySelector('#leave-form').onsubmit = async event => { event.preventDefault(); try { await api('/api/leave-requests', { method: 'POST', body: Object.fromEntries(new FormData(event.currentTarget)) }); root.remove(); toast('Leave request submitted.'); await operations(target); } catch (error) { toast(error.message, true); } };
}

function passwordDialog() {
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">ACCOUNT SECURITY</p><h2>Change password</h2></div><button class="close-btn" data-action="close-modal">×</button></div><form id="password-form" class="form-stack"><label>Current password<input name="current_password" type="password" required></label><label>New password<input name="new_password" type="password" minlength="10" required><small class="muted">Use at least 10 characters.</small></label><label>Confirm new password<input name="confirm_password" type="password" minlength="10" required></label><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">Update password</button></div></form>`);
  root.querySelector('#password-form').onsubmit = async event => { event.preventDefault(); const form = Object.fromEntries(new FormData(event.currentTarget)); if (form.new_password !== form.confirm_password) { toast('The new passwords do not match.', true); return; } try { await api('/api/me/password', { method: 'POST', body: { current_password: form.current_password, new_password: form.new_password } }); root.remove(); toast('Password updated successfully.'); } catch (error) { toast(error.message, true); } };
}

async function showNotifications() {
  const result = await api('/api/notifications');
  const unread = result.notifications.filter(item => !item.read_at).length;
  const rows = result.notifications.map(item => `<article class="notification-item ${item.read_at ? '' : 'unread'}"><strong>${esc(item.title)}</strong><p>${esc(item.message)}</p><small>${dateTime(item.created_at)}</small>${!item.read_at ? `<button class="text-btn" data-notification-read="${item.id}">Mark read</button>` : ''}</article>`).join('');
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">SYSTEM NOTIFICATIONS</p><h2>Notifications${unread ? ` (${unread})` : ''}</h2></div><button class="close-btn" data-action="close-modal">×</button></div><div class="notification-list">${rows || '<div class="empty-state">No notifications</div>'}</div><div class="modal-actions"><button class="btn secondary" data-action="notifications-read-all">Mark all as read</button></div>`);
  root.querySelectorAll('[data-notification-read]').forEach(button => button.onclick = async () => { await api(`/api/notifications/${button.dataset.notificationRead}/read`, { method: 'POST', body: {} }); root.remove(); refreshNotificationBell(); showNotifications(); });
  root.querySelector('[data-action="notifications-read-all"]').onclick = async () => { await api('/api/notifications/read-all', { method: 'POST', body: {} }); root.remove(); refreshNotificationBell(); toast('Notifications marked as read.'); };
}

function shiftDialog(target) {
  const employeeOptions = '<option value="">Choose employee</option>';
  api('/api/staff').then(result => {
    const root = modal(`<div class="modal-head"><div><p class="eyebrow">STAFF OPERATIONS</p><h2>Schedule shift</h2></div><button class="close-btn" data-action="close-modal">×</button></div><form id="shift-form" class="form-stack"><label>Employee<select name="user_id" required>${employeeOptions}${result.staff.filter(person => person.role === 'employee' && Number(person.is_active)).map(person => `<option value="${person.id}">${esc(person.full_name)}</option>`).join('')}</select></label><div class="form-grid"><label>Branch<select name="branch_id" required>${state.catalog.branches.map(branch => `<option value="${branch.id}">${esc(branch.name)}</option>`).join('')}</select></label><label>Date<input name="shift_date" type="date" required></label></div><div class="form-grid"><label>Start<input name="start_time" type="time" required></label><label>End<input name="end_time" type="time" required></label></div><label>Notes<textarea name="notes" maxlength="255"></textarea><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">Save shift</button></div></form>`);
    root.querySelector('#shift-form').onsubmit = async event => { event.preventDefault(); try { await api('/api/shifts', { method: 'POST', body: Object.fromEntries(new FormData(event.currentTarget)) }); root.remove(); toast('Shift scheduled.'); await operations(target); } catch (error) { toast(error.message, true); } };
  }).catch(error => toast(error.message, true));
}

async function transfers(target) {
  const result = await api('/api/stock-transfers');
  const rows = result.transfers.map(item => `<tr><td><strong>${esc(item.transfer_number)}</strong></td><td>${esc(item.from_branch_name)} → ${esc(item.to_branch_name)}</td><td>${esc(item.requested_by_name)}</td><td>${item.items.map(line => `${esc(line.product_name)} × ${line.quantity}`).join(', ')}</td><td><span class="status-pill">${esc(item.status)}</span></td><td>${state.user.role === 'manager' && item.status === 'pending' ? `<button class="btn secondary small" data-action="approve-transfer" data-id="${item.id}">Approve</button>` : ''}${item.status === 'in_transit' && Number(item.to_branch_id) === Number(state.user.branch_id) ? `<button class="btn primary small" data-action="receive-transfer" data-id="${item.id}">Receive</button>` : ''}</td></tr>`).join('');
  target.innerHTML = `${pageHeading('INVENTORY CONTROL', 'Stock transfers', 'Request, approve and receive stock between branches.', '<button class="btn primary" data-action="new-transfer">+ New transfer</button>')}<section class="section-card table-card"><div class="table-wrap"><table><thead><tr><th>Transfer</th><th>Route</th><th>Requested by</th><th>Items</th><th>Status</th><th>Action</th></tr></thead><tbody>${rows || '<tr><td colspan="6"><div class="empty-state">No stock transfers</div></td></tr>'}</tbody></table></div></section>`;
  target.querySelector('[data-action="new-transfer"]').onclick = () => transferDialog(target);
  target.querySelectorAll('[data-action="approve-transfer"], [data-action="receive-transfer"]').forEach(button => button.onclick = async () => { const action = button.dataset.action === 'approve-transfer' ? 'approve' : 'receive'; try { await api(`/api/stock-transfers/${button.dataset.id}/${action}`, { method: 'POST', body: {} }); toast(`Transfer ${action}d.`); await transfers(target); } catch (error) { toast(error.message, true); } });
}

async function stocktake(target) {
  const [counts, products] = await Promise.all([api('/api/stock-counts'), api(`/api/products${state.user.role === 'manager' ? '' : `?branch_id=${state.user.branch_id}`}`)]);
  const rows = counts.counts.map(item => `<tr><td>${dateTime(item.created_at)}</td><td>${esc(item.branch_name)}</td><td>${esc(item.counted_by_name)}</td><td>${esc(item.status)}</td><td>${item.status === 'submitted' && state.user.role === 'manager' ? `<button class="btn primary small" data-action="approve-count" data-id="${item.id}">Approve & apply</button>` : ''}</td></tr>`).join('');
  const productOptions = products.products.filter(item => Number(item.quantity) >= 0).map(item => `<option value="${item.variant_id}">${esc(item.name)} ${esc(item.color || '')} ${esc(item.size || '')} — system ${item.quantity}</option>`).join('');
  target.innerHTML = `${pageHeading('INVENTORY CONTROL', 'Stocktake', 'Record a physical count and let the manager approve variances.', '<button class="btn primary" data-action="new-count">+ New stock count</button>')}<section class="section-card table-card"><div class="table-wrap"><table><thead><tr><th>Date</th><th>Branch</th><th>Counted by</th><th>Status</th><th>Action</th></tr></thead><tbody>${rows || '<tr><td colspan="5"><div class="empty-state">No stock counts</div></td></tr>'}</tbody></table></div></section>`;
  target.querySelector('[data-action="new-count"]').onclick = () => {
    const root = modal(`<div class="modal-head"><div><p class="eyebrow">INVENTORY CONTROL</p><h2>New stock count</h2></div><button class="close-btn" data-action="close-modal">×</button></div><form id="count-form" class="form-stack"><label>Branch<select name="branch_id" required>${state.catalog.branches.map(branch => `<option value="${branch.id}">${esc(branch.name)}</option>`).join('')}</select></label><label>Product<select name="variant_id" required>${productOptions}</select></label><label>Physical quantity<input name="counted_quantity" type="number" min="0" required></label><label>Reason (optional)<input name="reason" maxlength="255"></label><label>Notes<textarea name="notes" maxlength="500"></textarea><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">Submit count</button></div></form>`);
    root.querySelector('#count-form').onsubmit = async event => { event.preventDefault(); const form = Object.fromEntries(new FormData(event.currentTarget)); try { await api('/api/stock-counts', { method: 'POST', body: { branch_id: form.branch_id, notes: form.notes, items: [{ variant_id: form.variant_id, counted_quantity: form.counted_quantity, reason: form.reason }] } }); root.remove(); toast('Stock count submitted for approval.'); await stocktake(target); } catch (error) { toast(error.message, true); } };
  };
  target.querySelectorAll('[data-action="approve-count"]').forEach(button => button.onclick = async () => { if (!confirm('Approve this stock count and apply its variances to inventory?')) return; try { await api(`/api/stock-counts/${button.dataset.id}/approve`, { method: 'POST', body: {} }); toast('Stock count approved and inventory updated.'); await stocktake(target); } catch (error) { toast(error.message, true); } });
}

function transferDialog(target) {
  api('/api/products').then(result => {
    const productOptions = result.products.filter(item => Number(item.quantity) > 0).map(item => `<option value="${item.variant_id}">${esc(item.name)} ${esc(item.color || '')} ${esc(item.size || '')} (${item.quantity})</option>`).join('');
    const root = modal(`<div class="modal-head"><div><p class="eyebrow">INVENTORY CONTROL</p><h2>New stock transfer</h2></div><button class="close-btn" data-action="close-modal">×</button></div><form id="transfer-form" class="form-stack"><div class="form-grid"><label>From branch<select name="from_branch_id" required>${state.catalog.branches.map(branch => `<option value="${branch.id}">${esc(branch.name)}</option>`).join('')}</select></label><label>To branch<select name="to_branch_id" required>${state.catalog.branches.map(branch => `<option value="${branch.id}">${esc(branch.name)}</option>`).join('')}</select></label></div><label>Product<select name="variant_id" required>${productOptions}</select></label><label>Quantity<input name="quantity" type="number" min="1" required></label><label>Notes<textarea name="notes" maxlength="500"></textarea></label><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">Request transfer</button></div></form>`);
    root.querySelector('#transfer-form').onsubmit = async event => { event.preventDefault(); const form = Object.fromEntries(new FormData(event.currentTarget)); try { await api('/api/stock-transfers', { method: 'POST', body: { from_branch_id: form.from_branch_id, to_branch_id: form.to_branch_id, notes: form.notes, items: [{ variant_id: form.variant_id, quantity: form.quantity }] } }); root.remove(); toast('Transfer requested.'); await transfers(target); } catch (error) { toast(error.message, true); } };
  }).catch(error => toast(error.message, true));
}

async function auditPage(target) {
  const result = await api('/api/activity-logs');
  const rows = result.logs.map(log => `<tr><td>${dateTime(log.created_at)}</td><td>${esc(log.user_name || 'System')}</td><td>${esc(log.action.replaceAll('_', ' '))}</td><td>${esc(log.entity_type || '—')} ${log.entity_id || ''}</td><td>${esc(log.branch_name || '—')}</td><td><small>${esc(log.ip_address || '—')}</small></td></tr>`).join('');
  target.innerHTML = `${pageHeading('SECURITY & ACCOUNTABILITY', 'Audit log', 'Review important actions performed by managers and employees.')}<section class="section-card table-card"><div class="table-wrap"><table><thead><tr><th>Date</th><th>User</th><th>Action</th><th>Entity</th><th>Branch</th><th>IP</th></tr></thead><tbody>${rows || '<tr><td colspan="6"><div class="empty-state">No audit activity</div></td></tr>'}</tbody></table></div></section>`;
}

async function branches(target) {
  const result = await api('/api/branches');
  target.innerHTML = `${pageHeading('BRANCH MANAGEMENT', 'Branches', 'Manage branch locations and contact details.', '<button class="btn primary" data-action="new-branch">+ Add branch</button>')}
    <div class="branch-grid">${result.branches.map(b => `<article class="branch-card"><div class="branch-card-top"><span class="branch-symbol">⌖</span><span class="stock-pill ${Number(b.is_active) ? 'good' : 'low'}">${Number(b.is_active) ? 'Active' : 'Inactive'}</span></div><h2>${esc(b.name)}</h2><p class="branch-code">${esc(b.code)}</p><p>${esc(b.address || 'No address provided')}</p><p>${esc(b.phone || 'No phone provided')}</p><div class="branch-actions"><button class="btn secondary small" data-action="edit-branch" data-id="${b.id}">Edit</button><button class="btn secondary small danger-text" data-action="toggle-branch" data-id="${b.id}" data-active="${b.is_active}">${Number(b.is_active) ? 'Deactivate' : 'Activate'}</button></div></article>`).join('')}</div>`;
  target.querySelector('[data-action="new-branch"]').onclick = () => branchDialog();
  target.querySelectorAll('[data-action="edit-branch"]').forEach(el => el.onclick = () => branchDialog(result.branches.find(b => Number(b.id) === Number(el.dataset.id))));
  target.querySelectorAll('[data-action="toggle-branch"]').forEach(el => el.onclick = async () => {
    const active = Number(el.dataset.active) === 1;
    try { await api(`/api/branches/${el.dataset.id}`, { method: 'PATCH', body: { is_active: !active } }); toast('Branch status updated.'); await branches(target); } catch (error) { toast(error.message, true); }
  });
}

function branchDialog(branch = null) {
  const root = modal(`<div class="modal-head"><div><p class="eyebrow">BRANCH MANAGEMENT</p><h2>${branch ? 'Edit branch' : 'Add branch'}</h2></div><button class="close-btn" data-action="close-modal">×</button></div>
    <form id="branch-form" class="form-stack"><label>Branch name<input name="name" required maxlength="120" value="${esc(branch?.name || '')}"></label><label>Branch code<input name="code" ${branch ? 'disabled' : 'required'} maxlength="20" value="${esc(branch?.code || '')}" placeholder="e.g. KINONDONI-002"></label><label>Address<input name="address" value="${esc(branch?.address || '')}"></label><label>Phone number<input name="phone" value="${esc(branch?.phone || '')}"></label><div class="modal-actions"><button type="button" class="btn secondary" data-action="close-modal">Cancel</button><button class="btn primary">${branch ? 'Save' : 'Add branch'}</button></div></form>`);
  root.querySelector('#branch-form').onsubmit = async event => {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    try { await api(branch ? `/api/branches/${branch.id}` : '/api/branches', { method: branch ? 'PATCH' : 'POST', body: form }); root.remove(); toast('Branch saved.'); state.catalog = await api('/api/catalog'); await renderPage(); } catch (error) { toast(error.message, true); }
  };
}

async function movements(target) {
  const archived = target.dataset.archived === 'true';
  const query = new URLSearchParams();
  if (state.branch) query.set('branch_id', state.branch);
  if (archived) query.set('archived', '1');
  const queryString = query.toString();
  const result = await api(`/api/stock/movements${queryString ? `?${queryString}` : ''}`);
  const historyAction = archived
    ? '<button class="btn secondary" data-action="restore-stock-history">Restore archived history</button>'
    : '<button class="btn secondary danger-text" data-action="archive-stock-history">Archive history</button>';
  target.innerHTML = `${pageHeading('INVENTORY AUDIT', 'Stock history', 'Audit trail of stock receipts, adjustments, and sales.', `<select id="movement-branch" class="filter-select"><option value="">All branches</option>${state.catalog.branches.map(b => `<option value="${b.id}" ${String(state.branch) === String(b.id) ? 'selected' : ''}>${esc(b.name)}</option>`).join('')}</select><select id="movement-archive-filter" class="filter-select"><option value="active" ${!archived ? 'selected' : ''}>Current history</option><option value="archived" ${archived ? 'selected' : ''}>Archived history</option></select>${historyAction}`)}
    <div class="section-card table-card"><div class="table-wrap"><table><thead><tr><th>Product</th><th>Branch</th><th>Type</th><th>Change</th><th>Before → after</th><th>Reason</th><th>User</th><th>Date</th></tr></thead><tbody>${result.movements.length ? result.movements.map(m => `<tr><td><strong>${esc(m.product_name)}</strong><small class="table-sub">${esc(m.color || '')} ${esc(m.size || '')}</small></td><td>${esc(m.branch_name)}</td><td>${esc(m.movement_type.replaceAll('_', ' '))}</td><td class="${Number(m.quantity_change) > 0 ? 'positive' : 'negative'}">${Number(m.quantity_change) > 0 ? '+' : ''}${m.quantity_change}</td><td>${m.quantity_before} → ${m.quantity_after}</td><td>${esc(m.reason || '—')}</td><td>${esc(m.user_name || '—')}</td><td>${dateTime(m.created_at)}</td></tr>`).join('') : '<tr><td colspan="8"><div class="empty-state"><span>↕</span><strong>No stock movements found</strong></div></td></tr>'}</tbody></table></div></div>`;
  target.querySelector('#movement-branch').onchange = e => { state.branch = e.target.value; movements(target); };
  target.querySelector('#movement-archive-filter').onchange = e => { target.dataset.archived = String(e.target.value === 'archived'); movements(target); };
}

async function customerPhones(target) {
  const result = await api('/api/customer-phones');
  target.innerHTML = `${pageHeading('CUSTOMER CONTACTS', 'Customer phones', 'Select POS customer numbers to save in the system or export together as a CSV.', '<button class="btn secondary" data-action="download-contacts" disabled>Download selected CSV</button><button class="btn primary" data-action="save-contacts" disabled>Save selected</button>')}
    <div class="section-card table-card"><div class="table-wrap"><table><thead><tr><th><input type="checkbox" data-contact-select-all aria-label="Select all phone numbers"></th><th>Customer name</th><th>Phone number</th><th>Last POS sale</th><th>Sales</th><th>Saved</th></tr></thead><tbody>${result.phones.length ? result.phones.map(contact => `<tr><td><input type="checkbox" data-contact-phone="${esc(contact.phone)}" data-contact-name="${esc(contact.customer_name || '')}" aria-label="Select ${esc(contact.customer_name || contact.phone)}"></td><td><strong>${esc(contact.customer_name || '—')}</strong></td><td><div class="customer-phone-cell"><strong>${esc(contact.phone)}</strong><button class="icon-btn" data-action="customer-receipts" data-phone="${esc(contact.phone)}" title="Show receipts" aria-label="Show receipts for ${esc(contact.phone)}">↗</button></div></td><td>${dateTime(contact.last_sale_at)}</td><td>${Number(contact.sale_count)}</td><td><span class="status-pill">${Number(contact.is_saved) ? 'Saved' : 'Not saved'}</span></td></tr>`).join('') : '<tr><td colspan="6"><div class="empty-state"><span>☎</span><strong>No POS phone numbers yet</strong><p>Numbers entered at checkout will appear here.</p></div></td></tr>'}</tbody></table></div></div>`;
  const selectedContacts = () => [...target.querySelectorAll('[data-contact-phone]:checked')].map(input => ({
    phone: input.dataset.contactPhone,
    name: input.dataset.contactName || '',
  }));
  const selectedPhones = () => selectedContacts().map(contact => contact.phone);
  const saveButton = target.querySelector('[data-action="save-contacts"]');
  const downloadButton = target.querySelector('[data-action="download-contacts"]');
  const selectAll = target.querySelector('[data-contact-select-all]');
  const updateButtons = () => {
    const hasSelection = selectedPhones().length > 0;
    saveButton.disabled = !hasSelection;
    downloadButton.disabled = !hasSelection;
  };
  target.querySelectorAll('[data-contact-phone]').forEach(input => input.addEventListener('change', updateButtons));
  selectAll.addEventListener('change', () => {
    target.querySelectorAll('[data-contact-phone]').forEach(input => { input.checked = selectAll.checked; });
    updateButtons();
  });
  saveButton.onclick = async () => {
    const phones = selectedPhones();
    if (!phones.length) return;
    saveButton.disabled = true;
    try {
      const saved = await api('/api/customer-phones/save', { method: 'POST', body: { phones } });
      toast(`${saved.saved_count} phone number${saved.saved_count === 1 ? '' : 's'} saved.`);
      await customerPhones(target);
    } catch (error) {
      toast(error.message, true);
      updateButtons();
    }
  };
  downloadButton.onclick = () => {
    const csv = [['Customer name', 'Phone number'], ...selectedContacts().map(contact => [contact.name, contact.phone])]
      .map(row => row.map(value => `"${String(value).replaceAll('"', '""')}"`).join(',')).join('\r\n');
    const url = URL.createObjectURL(new Blob(['\uFEFF', csv], { type: 'text/csv;charset=utf-8' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = 'international-trend-customer-phones.csv';
    link.click();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
  };
}

function bindNavigation(target) {
  target.querySelectorAll('[data-page]').forEach(el => el.onclick = () => {
    navigateToPage(el.dataset.page);
  });
}

document.addEventListener('click', async event => {
  const control = event.target.closest('[data-action]');
  if (!control) return;
  if (control.matches('a')) event.preventDefault();
  const action = control.dataset.action;
  try {
    if (action === 'install-app') {
      if (!deferredInstallPrompt) {
        toast('Install is available from your browser menu when the site is served securely.');
        return;
      }
      await deferredInstallPrompt.prompt();
      const choice = await deferredInstallPrompt.userChoice;
      if (choice.outcome === 'accepted') toast('Installing International Trend Unisex.');
      deferredInstallPrompt = null;
      document.querySelectorAll('[data-install-app]').forEach(item => { item.hidden = true; });
    }
    if (action === 'open-shop') renderShop();
    if (action === 'shop-back') initialize();
    if (action === 'shop-toggle-account') {
      state.shop.accountMode = state.shop.accountMode === 'register' ? 'login' : 'register';
      renderShopPage();
    }
    if (action === 'shop-images') {
      const product = state.shop.products.find(item => Number(item.product_id) === Number(control.dataset.id));
      const images = product?.image_paths?.length ? product.image_paths : product?.image_path ? [product.image_path] : [];
      if (!product || !images.length) throw new Error('No product photos are available.');
      modal(`<div class="modal-head"><div><p class="eyebrow">PRODUCT PREVIEW</p><h2>${esc(product.name)}</h2></div><button class="close-btn" data-action="close-modal" aria-label="Close preview">×</button></div>
        <div class="shop-gallery-grid">${images.map((image, index) => `<img src="${esc(image)}" alt="${esc(product.name)} photo ${index + 1}">`).join('')}</div>`);
    }
    if (action === 'shop-add') {
      const product = state.shop.products.find(item => Number(item.product_id) === Number(control.dataset.id));
      if (!product) throw new Error('This product is no longer available.');
      const card = control.closest('.shop-product-card');
      const variant = shopVariantSelection(card, product);
      if (!variant) throw new Error('Choose an available color and size.');
      const selectionKey = `${product.product_id}:${variant.color_id ?? 'null'}:${variant.size_id ?? 'null'}`;
      const item = state.shop.cart.find(cartItem => cartItem.selection_key === selectionKey);
      if (item) {
        if (item.quantity >= Number(variant.quantity)) throw new Error('There is not enough stock at this branch.');
        item.quantity++;
        item.allocations = allocateShopVariantSources(item.stock_sources, item.quantity);
      } else {
        const cartItem = {
          ...variant,
          name: product.name,
          selection_key: selectionKey,
          available_quantity: Number(variant.quantity),
          quantity: 1,
        };
        cartItem.allocations = allocateShopVariantSources(cartItem.stock_sources, cartItem.quantity);
        state.shop.cart.push(cartItem);
      }
      renderShopPage();
    }
    if (action === 'shop-qty-minus' || action === 'shop-qty-plus' || action === 'shop-clear-cart') {
      const item = state.shop.cart.find(cartItem => cartItem.selection_key === control.dataset.id);
      if (action === 'shop-clear-cart') state.shop.cart = [];
      else if (item && action === 'shop-qty-minus') {
        if (item.quantity <= 1) state.shop.cart = state.shop.cart.filter(cartItem => cartItem !== item);
        else {
          item.quantity--;
          item.allocations = allocateShopVariantSources(item.stock_sources, item.quantity);
        }
      } else if (item && action === 'shop-qty-plus') {
        if (item.quantity >= Number(item.available_quantity)) throw new Error('There is not enough stock at this branch.');
        item.quantity++;
        item.allocations = allocateShopVariantSources(item.stock_sources, item.quantity);
      }
      renderShopPage();
    }
    if (action === 'shop-checkout') {
      if (!state.shop.customer) {
        state.shop.accountMode = 'login';
        renderShopPage();
        document.querySelector('#shop-account-form input[name="username"]')?.focus();
        return;
      }
      if (!state.shop.cart.length) return;
      control.disabled = true;
      const result = await api('/api/customer/orders', {
        method: 'POST',
        shopCsrf: true,
        body: {
          branch_id: state.shop.branch,
          items: state.shop.cart.flatMap(item => item.allocations),
        },
      });
      state.shop.cart = [];
      toast(`Order ${result.order_number} placed. ${result.email_sent ? 'The manager was emailed.' : 'The manager will see it in the orders inbox.'}`);
      await renderShop();
    }
    if (action === 'shop-logout') {
      await api('/api/customer/logout', { method: 'POST', body: {}, shopCsrf: true });
      state.shop.customer = null;
      renderShopPage();
    }
    if (action === 'shop-refresh-orders') loadCustomerOrders();
    if (action === 'refresh-orders') managerOrders(document.querySelector('#page-content'));
    if (action === 'customer-receipts') await showCustomerReceipts(control.dataset.phone);
    if (action === 'archive-sales-history' || action === 'restore-sales-history') {
      const target = document.querySelector('#page-content');
      const employeeId = target.dataset.employeeId || null;
      const employeeName = target.querySelector('#sales-employee-filter option:checked')?.textContent || 'all employees';
      const archive = action === 'archive-sales-history';
      const operation = archive ? 'archive' : 'restore';
      const message = archive
        ? `Archive all POS history for ${employeeName} across all dates? Receipts, financial reports, and stock quantities will remain unchanged.`
        : `Restore archived POS history for ${employeeName} across all dates?`;
      if (!confirm(message)) return;
      const result = await api(`/api/sales/${operation}`, { method: 'POST', body: { employee_id: employeeId } });
      toast(`${result[archive ? 'archived_count' : 'restored_count']} POS history records ${archive ? 'archived' : 'restored'}.`);
      await sales(target);
    }
    if (action === 'reset-sales-history') {
      const target = document.querySelector('#page-content');
      const confirmation = prompt('This permanently deletes all sales records, sale items, and payments. Type RESET to continue:');
      if (confirmation !== 'RESET') return;
      const result = await api('/api/sales/reset', { method: 'POST', body: { confirmation } });
      toast(`${result.deleted_count} sales records permanently deleted.`);
      target.dataset.archived = 'false';
      await sales(target);
    }
    if (action === 'archive-stock-history') {
      const scope = state.branch ? `at ${state.catalog.branches.find(branch => String(branch.id) === String(state.branch))?.name || 'the selected branch'}` : 'at all branches';
      if (!confirm(`Archive stock movement history ${scope}? Current stock quantities, sales, receipts, and financial reports will not be changed.`)) return;
      const result = await api('/api/stock/movements/archive', { method: 'POST', body: { branch_id: state.branch || null } });
      toast(`${result.archived_count} stock movement records archived. Stock quantities were not changed.`);
      await movements(document.querySelector('#page-content'));
    }
    if (action === 'restore-stock-history') {
      const scope = state.branch ? `at ${state.catalog.branches.find(branch => String(branch.id) === String(state.branch))?.name || 'the selected branch'}` : 'at all branches';
      if (!confirm(`Restore archived stock movement history ${scope} to the current history list?`)) return;
      const result = await api('/api/stock/movements/restore', { method: 'POST', body: { branch_id: state.branch || null } });
      toast(`${result.restored_count} stock movement records restored.`);
      await movements(document.querySelector('#page-content'));
    }
    if (action === 'complete-order') {
      const orderId = control.dataset.id;
      const paymentMethod = document.querySelector(`[data-order-payment="${orderId}"]`)?.value;
      const paymentReference = document.querySelector(`[data-order-reference="${orderId}"]`)?.value || '';
      if (!confirm('Confirm that payment and fulfilment are complete? This records a sale, deducts stock, and includes the amount in sales summaries.')) return;
      control.disabled = true;
      const result = await api(`/api/orders/${orderId}/complete`, { method: 'POST', body: { payment_method: paymentMethod, payment_reference: paymentReference } });
      toast(`Order completed · ${result.receipt_number}${notificationWarning(result.notifications)}`, result.notifications?.receipt_email_sent === false && !result.notifications?.receipt_email_queued);
      await managerOrders(document.querySelector('#page-content'));
    }
    if (action === 'reject-order') {
      if (!confirm('Reject this order? Its reserved stock will become available to other customers.')) return;
      await api(`/api/orders/${control.dataset.id}/reject`, { method: 'POST', body: {} });
      toast('Order rejected; reserved stock is available again.');
      await managerOrders(document.querySelector('#page-content'));
    }
    if (action === 'menu') document.querySelector('#sidebar')?.classList.toggle('open');
    if (action === 'change-password') passwordDialog();
    if (action === 'notifications') await showNotifications();
    if (action === 'forgot-password') forgotPasswordDialog();
    if (action === 'print-report') window.print();
    if (action === 'reload') renderPage();
    if (action === 'logout') {
      await api('/api/logout', { method: 'POST', body: {} });
      state.user = null;
      state.cart = [];
      await initialize();
    }
    if (action === 'receipt') showReceipt(control.dataset.id);
    if (action === 'cancel-receipt') {
      document.querySelector('#modal-root')?.remove();
      navigateToPage('pos');
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }
    if (action === 'void-expense') {
      if (!confirm('Void this expense? It will remain in the audit history and stop counting toward totals.')) return;
      await api(`/api/expenses/${control.dataset.id}`, { method: 'DELETE' });
      toast('Expense voided; the entry remains in the audit history.');
      await finance(document.querySelector('#page-content'));
    }
    if (action === 'clear-cart') { state.cart = []; updateCart(); }
    if (action === 'checkout') {
      if (!state.cart.length) return;
      const customerNameInput = document.querySelector('#customer-name');
      const phoneInput = document.querySelector('#customer-phone');
      if (!customerNameInput.reportValidity() || !phoneInput.reportValidity()) return;
      control.disabled = true;
      const result = await api('/api/sales', { method: 'POST', body: { branch_id: state.posBranch || state.user.branch_id, items: state.cart.map(i => ({ variant_id: i.variant_id, quantity: i.quantity, unit_price: i.unit_price, discount_percent: i.discount_percent })), payment_method: document.querySelector('#payment-method').value, customer_name: customerNameInput.value.trim(), customer_phone: phoneInput.value.trim() } });
      state.cart = [];
      const receiptStatus = result.notifications?.receipt_email_sent === true ? ' · Receipt emailed to manager' : '';
      const emailFailed = (result.notifications?.receipt_email_sent === false && !result.notifications?.receipt_email_queued) || result.notifications?.low_stock_email_queued === false;
      toast(`Sale completed · ${result.receipt_number}${receiptStatus}${notificationWarning(result.notifications)}`, Boolean(emailFailed));
      await showReceipt(result.sale_id, true);
      await pos(document.querySelector('#page-content'));
    }
  } catch (error) {
    toast(error.message, true);
    if (control.dataset.action === 'checkout') control.disabled = false;
    if (control.dataset.action === 'shop-checkout') control.disabled = false;
    if (control.dataset.action === 'complete-order') control.disabled = false;
  }
});

initialize().catch(error => {
  app.innerHTML = `<main class="auth-page"><section class="auth-card"><img class="auth-logo" src="/assets/shop-logo.png" alt="International Trend Unisex"><h1>Unable to connect</h1><p class="muted">${esc(error.message)}</p><p class="auth-foot">Make sure PHP and MySQL are running and the database settings in .env are correct.</p><button class="btn primary full" onclick="location.reload()">Try again</button></section></main>`;
});

window.addEventListener('afterprint', () => document.querySelector('#modal-root')?.remove());
