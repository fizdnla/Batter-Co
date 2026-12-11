// public/assets/js/pos.js

const PosApp = {
    produkList: [],
    cart: [],
    selectedKategori: '',
    searchQuery: '',
    paymentType: 'cash',

    async init() {
        const user = await Auth.init({ requireRoles: ['admin', 'karyawan'] });
        if (!user) return;

        await this.loadCategories();
        await this.loadProducts();
        this.bindEvents();
        this.renderCart();
    },

    bindEvents() {
        const searchInput = document.getElementById('posSearchInput');
        if (searchInput) {
            searchInput.addEventListener('input', (e) => {
                this.searchQuery = e.target.value.trim().toLowerCase();
                this.renderProducts();
            });
        }

        document.querySelectorAll('.pay-method-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('.pay-method-btn').forEach((b) => b.classList.remove('active'));
                btn.classList.add('active');
                this.paymentType = btn.dataset.method;

                const cashBox = document.getElementById('cashCalculatorBox');
                if (cashBox) {
                    cashBox.style.display = this.paymentType === 'cash' ? 'block' : 'none';
                }
            });
        });

        const cashInput = document.getElementById('posCashReceived');
        if (cashInput) {
            cashInput.addEventListener('input', () => this.updateChangeDisplay());
        }
    },

    async loadCategories() {
        const wrap = document.getElementById('posCategoryPills');
        if (!wrap) return;

        try {
            const res = await apiRequest('/kategori/index.php');
            let html = `<button class="pill-btn active" data-id="">Semua</button>`;
            (res.data || []).forEach((k) => {
                html += `<button class="pill-btn" data-id="${k.id}">${escapeHtml(k.nama_kategori)}</button>`;
            });
            wrap.innerHTML = html;

            wrap.querySelectorAll('.pill-btn').forEach((btn) => {
                btn.addEventListener('click', () => {
                    wrap.querySelectorAll('.pill-btn').forEach((b) => b.classList.remove('active'));
                    btn.classList.add('active');
                    this.selectedKategori = btn.dataset.id;
                    this.renderProducts();
                });
            });
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async loadProducts() {
        try {
            const res = await apiRequest('/produk/index.php');
            this.produkList = res.data || [];
            this.renderProducts();
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    renderProducts() {
        const grid = document.getElementById('posProductGrid');
        if (!grid) return;

        const filtered = this.produkList.filter((p) => {
            const matchKat = !this.selectedKategori || String(p.kategori_id) === String(this.selectedKategori);
            const matchSearch = !this.searchQuery || p.nama_produk.toLowerCase().includes(this.searchQuery);
            return matchKat && matchSearch;
        });

        if (filtered.length === 0) {
            grid.innerHTML = `<div class="empty-state" style="grid-column:1/-1;">Menu tidak ditemukan.</div>`;
            return;
        }

        grid.innerHTML = filtered
            .map((p) => {
                const isReady = p.tipe === 'ready_stock';
                const habis = isReady && Number(p.stok_ready) <= 0;

                return `
                <div class="pos-item-card ${habis ? 'disabled' : ''}" onclick="${habis ? '' : `PosApp.addItem(${p.id})`}">
                    <img src="${getImageUrl(p.gambar_url)}" alt="${escapeHtml(p.nama_produk)}" onerror="this.onerror=null;this.src='${FALLBACK_IMG}'">
                    <div class="pos-item-info">
                        <div class="pos-item-name">${escapeHtml(p.nama_produk)}</div>
                        <div class="pos-item-price">${formatRupiah(p.harga)}</div>
                        <div class="pos-item-stock">
                            ${isReady ? (habis ? 'Stok Habis' : `Stok: ${p.stok_ready}`) : 'Pre-Order'}
                        </div>
                    </div>
                </div>`;
            })
            .join('');
    },

    addItem(produkId) {
        const produk = this.produkList.find((p) => Number(p.id) === Number(produkId));
        if (!produk) return;

        const existing = this.cart.find((c) => Number(c.produk_id) === Number(produkId));
        const nextQty = existing ? existing.qty + 1 : 1;

        if (produk.tipe === 'ready_stock' && nextQty > Number(produk.stok_ready)) {
            showToast(`Stok ${produk.nama_produk} hanya tersisa ${produk.stok_ready}.`, 'error');
            return;
        }

        if (existing) {
            existing.qty = nextQty;
        } else {
            this.cart.push({
                produk_id: Number(produk.id),
                nama_produk: produk.nama_produk,
                harga: Number(produk.harga),
                tipe: produk.tipe,
                stok_ready: Number(produk.stok_ready),
                qty: 1,
                catatan_khusus: '',
            });
        }

        this.renderCart();
    },

    updateQty(produkId, delta) {
        const idx = this.cart.findIndex((c) => c.produk_id === produkId);
        if (idx === -1) return;

        const item = this.cart[idx];
        const nextQty = item.qty + delta;

        if (nextQty <= 0) {
            this.cart.splice(idx, 1);
        } else {
            if (item.tipe === 'ready_stock' && nextQty > item.stok_ready) {
                showToast(`Maksimal stok tersedia: ${item.stok_ready}.`, 'error');
                return;
            }
            item.qty = nextQty;
        }

        this.renderCart();
    },

    updateNote(produkId, text) {
        const item = this.cart.find((c) => c.produk_id === produkId);
        if (item) {
            item.catatan_khusus = text;
        }
    },

    clearCart() {
        this.cart = [];
        const cashInput = document.getElementById('posCashReceived');
        const noteInput = document.getElementById('posOrderNote');
        if (cashInput) cashInput.value = '';
        if (noteInput) noteInput.value = '';
        this.renderCart();
    },

    getTotal() {
        return this.cart.reduce((sum, item) => sum + item.harga * item.qty, 0);
    },

    updateChangeDisplay() {
        const total = this.getTotal();
        const received = Number(document.getElementById('posCashReceived')?.value || 0);
        const changeEl = document.getElementById('posChangeText');
        if (!changeEl) return;

        if (received <= 0) {
            changeEl.textContent = 'Rp 0';
            changeEl.style.color = 'var(--text-primary)';
            return;
        }

        const diff = received - total;
        changeEl.textContent = diff >= 0 ? formatRupiah(diff) : `Kurang ${formatRupiah(Math.abs(diff))}`;
        changeEl.style.color = diff >= 0 ? 'var(--success)' : 'var(--danger)';
    },

    renderCart() {
        const listEl = document.getElementById('posCartList');
        const totalEl = document.getElementById('posTotalText');
        const btnSubmit = document.getElementById('btnSubmitPos');
        if (!listEl || !totalEl) return;

        if (this.cart.length === 0) {
            listEl.innerHTML = `<div class="empty-state">Belum ada item dipilih.<br><small>Klik menu di sebelah kiri untuk menambahkan.</small></div>`;
            totalEl.textContent = 'Rp 0';
            if (btnSubmit) btnSubmit.disabled = true;
            this.updateChangeDisplay();
            return;
        }

        listEl.innerHTML = this.cart
            .map(
                (item) => `
            <div class="pos-cart-row">
                <div class="pos-cart-top">
                    <div>
                        <strong style="font-size:0.9rem;">${escapeHtml(item.nama_produk)}</strong>
                        <div style="font-size:0.8rem;color:var(--text-secondary);">${formatRupiah(item.harga)}</div>
                    </div>
                    <div class="qty-stepper">
                        <button type="button" onclick="PosApp.updateQty(${item.produk_id}, -1)">-</button>
                        <span>${item.qty}</span>
                        <button type="button" onclick="PosApp.updateQty(${item.produk_id}, 1)">+</button>
                    </div>
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:0.5rem;">
                    <input type="text" class="form-control" style="padding:0.3rem 0.5rem;font-size:0.8rem;" placeholder="Catatan item..." value="${escapeHtml(item.catatan_khusus)}" onchange="PosApp.updateNote(${item.produk_id}, this.value)">
                    <strong style="font-size:0.88rem;white-space:nowrap;">${formatRupiah(item.harga * item.qty)}</strong>
                </div>
            </div>`
            )
            .join('');

        totalEl.textContent = formatRupiah(this.getTotal());
        if (btnSubmit) btnSubmit.disabled = false;
        this.updateChangeDisplay();
    },

    async submitTransaction() {
        if (this.cart.length === 0) return;

        const total = this.getTotal();
        const cashReceived = Number(document.getElementById('posCashReceived')?.value || 0);

        if (this.paymentType === 'cash' && cashReceived > 0 && cashReceived < total) {
            showToast('Uang tunai yang diterima kurang dari total belanja.', 'error');
            return;
        }

        const btn = document.getElementById('btnSubmitPos');
        if (btn) btn.disabled = true;

        try {
            const payload = {
                payment_type: this.paymentType,
                catatan_pesanan: document.getElementById('posOrderNote')?.value || '',
                items: this.cart.map((c) => ({
                    produk_id: c.produk_id,
                    qty: c.qty,
                    catatan_khusus: c.catatan_khusus,
                })),
            };

            const res = await apiRequest('/pesanan/pos_offline.php', {
                method: 'POST',
                body: payload,
            });

            showToast('Transaksi POS berhasil!', 'success');
            this.showReceipt(res.data, cashReceived);
            this.clearCart();
            await this.loadProducts();
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    },

    showReceipt(trx, cashReceived) {
        const modal = document.getElementById('receiptModal');
        const body = document.getElementById('receiptBody');
        if (!modal || !body) return;

        const kembalian = trx.payment_type === 'cash' && cashReceived >= trx.total_harga
            ? cashReceived - trx.total_harga
            : 0;

        const itemsLines = (trx.items || [])
            .map(
                (i) => `
            <div style="display:flex;justify-content:space-between;margin-bottom:4px;">
                <span>${escapeHtml(i.nama_produk)} (${i.qty}x)</span>
                <span>${formatRupiah(i.subtotal)}</span>
            </div>`
            )
            .join('');

        body.innerHTML = `
            <div class="receipt-box">
                <div style="text-align:center;margin-bottom:10px;">
                    <strong>BATTER & CO. BAKERY</strong><br>
                    <small>Struk Pembayaran Kasir POS</small>
                </div>
                <hr style="border:none;border-top:1px dashed #333;margin:8px 0;">
                <div>No. Invoice : ${escapeHtml(trx.no_invoice)}</div>
                <div>Kasir       : ${escapeHtml(trx.kasir)}</div>
                <div>Metode      : ${escapeHtml(trx.payment_type.toUpperCase())}</div>
                <hr style="border:none;border-top:1px dashed #333;margin:8px 0;">
                ${itemsLines}
                <hr style="border:none;border-top:1px dashed #333;margin:8px 0;">
                <div style="display:flex;justify-content:space-between;font-weight:bold;">
                    <span>TOTAL</span>
                    <span>${formatRupiah(trx.total_harga)}</span>
                </div>
                ${
                    trx.payment_type === 'cash' && cashReceived > 0
                        ? `
                    <div style="display:flex;justify-content:space-between;"><span>Tunai</span><span>${formatRupiah(cashReceived)}</span></div>
                    <div style="display:flex;justify-content:space-between;"><span>Kembali</span><span>${formatRupiah(kembalian)}</span></div>
                `
                        : ''
                }
                <div style="text-align:center;margin-top:12px;">Terima kasih atas kunjungan Anda!</div>
            </div>
        `;

        modal.classList.add('open');
    },
};

document.addEventListener('DOMContentLoaded', () => {
    PosApp.init();
});