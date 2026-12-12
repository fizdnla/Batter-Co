// public/assets/js/pos.js

const PosApp = {
    produkList: [],
    memberList: [],
    cart: [],
    selectedKategori: '',
    searchQuery: '',
    paymentType: 'cash',
    activeShift: null,
    currentUserRole: null,

    async init() {
        const user = await Auth.init({ requireRoles: ['admin', 'karyawan'] });
        if (!user) return;

        this.currentUserRole = user.role;
        await this.loadShift();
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

        const memberInput = document.getElementById('posMemberSearch');
        if (memberInput) {
            let timer;
            memberInput.addEventListener('input', () => {
                clearTimeout(timer);
                timer = setTimeout(() => this.searchMembers(memberInput.value.trim()), 280);
            });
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
        const memberInput = document.getElementById('posMemberSearch');
        const memberId = document.getElementById('posMemberId');
        const memberResults = document.getElementById('posMemberResults');
        if (cashInput) cashInput.value = '';
        if (noteInput) noteInput.value = '';
        if (memberInput) memberInput.value = '';
        if (memberId) memberId.value = '';
        if (memberResults) memberResults.style.display = 'none';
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
        if (btnSubmit) btnSubmit.disabled = !this.activeShift;
        this.updateChangeDisplay();
    },

    async loadShift() {
        const panel = document.getElementById('posShiftPanel');
        if (!panel) return;
        try {
            const res = await apiRequest('/pos/shift.php');
            this.activeShift = res.data?.active_shift || null;
            this.renderShiftPanel();
            this.renderCart();
        } catch (err) {
            this.activeShift = null;
            panel.innerHTML = `<span style="color:var(--danger);">${escapeHtml(err.message)}</span>`;
            this.renderCart();
        }
    },

    renderShiftPanel() {
        const panel = document.getElementById('posShiftPanel');
        if (!panel) return;
        if (!this.activeShift) {
            if (this.currentUserRole === 'admin') {
                panel.innerHTML = `
                    <strong>Shift belum dibuka</strong>
                    <small style="display:block;color:var(--text-secondary);margin-top:0.35rem;">
                        Shift hanya dapat dibuka oleh karyawan/kasir. Admin dapat menutup shift admin yang masih berjalan.
                    </small>
                `;
                return;
            }
            panel.innerHTML = `
                <strong>Shift belum dibuka</strong>
                <div style="display:flex;gap:0.5rem;align-items:end;margin-top:0.5rem;flex-wrap:wrap;">
                    <div class="form-group" style="margin:0;flex:1;min-width:140px;">
                        <label for="shiftOpeningCash" style="font-size:0.78rem;">Modal awal kas (Rp)</label>
                        <input type="number" id="shiftOpeningCash" class="form-control" min="0" step="1" value="0">
                    </div>
                    <button type="button" class="btn btn-primary btn-sm" onclick="PosApp.openShift()">Buka Shift</button>
                </div>
                <small style="display:block;color:var(--text-secondary);margin-top:0.4rem;">Transaksi POS hanya dapat dibuat selama shift berjalan.</small>
            `;
            return;
        }

        panel.innerHTML = `
            <div style="display:flex;justify-content:space-between;gap:0.5rem;align-items:center;flex-wrap:wrap;">
                <div>
                    <strong>Shift berjalan</strong>
                    <div style="font-size:0.8rem;color:var(--text-secondary);">Dibuka ${formatTanggal(this.activeShift.dibuka_pada)} · Modal ${formatRupiah(this.activeShift.modal_awal)}</div>
                    <div style="font-size:0.8rem;color:var(--text-secondary);">Kas seharusnya: <strong>${formatRupiah(this.activeShift.kas_teoritis)}</strong></div>
                </div>
                <button type="button" class="btn btn-danger btn-sm" onclick="PosApp.closeShift()">Tutup Shift</button>
            </div>
        `;
    },

    async openShift() {
        const modalAwal = document.getElementById('shiftOpeningCash')?.value || '';
        try {
            const res = await apiRequest('/pos/shift.php', {
                method: 'POST',
                body: { action: 'open', modal_awal: modalAwal },
            });
            showToast(res.message, 'success');
            await this.loadShift();
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async closeShift() {
        if (this.cart.length > 0) {
            showToast('Selesaikan atau kosongkan keranjang POS sebelum menutup shift.', 'error');
            return;
        }
        const counted = prompt('Masukkan jumlah kas fisik saat shift ditutup (Rupiah):');
        if (counted === null) return;
        if (!/^\d+$/.test(counted.trim())) {
            showToast('Jumlah kas harus berupa angka Rupiah bulat.', 'error');
            return;
        }
        const note = prompt('Catatan penutupan shift (opsional):') || '';
        try {
            const res = await apiRequest('/pos/shift.php', {
                method: 'POST',
                body: { action: 'close', kas_dihitung: counted.trim(), catatan: note.trim() },
            });
            showToast(`${res.message} Kas seharusnya ${formatRupiah(res.data.kas_seharusnya)}, dihitung ${formatRupiah(res.data.kas_dihitung)}, selisih ${formatRupiah(res.data.selisih_kas)}.`, 'success');
            await this.loadShift();
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async searchMembers(query) {
        const results = document.getElementById('posMemberResults');
        if (!results) return;
        if (!query) {
            results.style.display = 'none';
            results.innerHTML = '';
            return;
        }
        try {
            const res = await apiRequest(`/users/index.php?q=${encodeURIComponent(query)}&role=pelanggan&active=1`);
            const members = res.data || [];
            this.memberList = members;
            if (!members.length) {
                results.innerHTML = '<div style="padding:0.65rem;color:var(--text-secondary);">Member tidak ditemukan.</div>';
            } else {
                results.innerHTML = members.map((m) => `
                    <button type="button" style="display:block;width:100%;text-align:left;padding:0.65rem;border:none;border-bottom:1px solid var(--border);background:#fff;cursor:pointer;" onclick="PosApp.selectMember(${m.id})">
                        <strong>${escapeHtml(m.nama)}</strong><br>
                        <small>${escapeHtml(m.email)}${m.no_telp ? ` • ${escapeHtml(m.no_telp)}` : ''}</small>
                    </button>
                `).join('');
            }
            results.style.display = 'block';
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    selectMember(id) {
        const member = this.memberList.find((m) => Number(m.id) === Number(id));
        if (!member) return;
        const nama = member.nama;
        const phone = member.no_telp || '';
        document.getElementById('posMemberId').value = id;
        document.getElementById('posMemberSearch').value = `${nama}${phone ? ` • ${phone}` : ''}`;
        document.getElementById('posMemberResults').style.display = 'none';
        showToast(`Member ${nama} terhubung ke pesanan.`, 'success');
    },

    async openHistory() {
        const modal = document.getElementById('posHistoryModal');
        const body = document.getElementById('posHistoryBody');
        if (!modal || !body) return;
        modal.classList.add('open');
        body.innerHTML = 'Memuat transaksi...';
        const now = new Date();
        const y = now.getFullYear();
        const m = String(now.getMonth() + 1).padStart(2, '0');
        const d = String(now.getDate()).padStart(2, '0');
        try {
            const res = await apiRequest(`/pesanan/index.php?jenis_pesanan=offline&tanggal=${y}-${m}-${d}`);
            const orders = res.data || [];
            if (!orders.length) {
                body.innerHTML = '<div class="card empty-state">Belum ada transaksi POS hari ini.</div>';
                return;
            }
            body.innerHTML = orders.map((trx) => `
                <div style="display:flex;justify-content:space-between;gap:0.75rem;align-items:center;border-bottom:1px solid var(--border);padding:0.75rem 0;">
                    <div>
                        <strong>${escapeHtml(trx.no_invoice)}</strong><br>
                        <small>${formatTanggal(trx.tgl_pesanan)} • ${escapeHtml(trx.nama_pelanggan)} • ${escapeHtml(trx.payment_type || '-').toUpperCase()}</small>
                    </div>
                    <div style="display:flex;align-items:center;gap:0.6rem;">
                        <strong style="color:var(--accent);">${formatRupiah(trx.total_harga)}</strong>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="PosApp.reprintReceipt(${trx.id})">Cetak Ulang</button>
                    </div>
                </div>
            `).join('');
        } catch (err) {
            body.innerHTML = `<div class="card empty-state">${escapeHtml(err.message)}</div>`;
        }
    },

    async reprintReceipt(orderId) {
        try {
            const res = await apiRequest(`/pesanan/index.php?id=${orderId}`);
            const trx = res.data;
            this.showReceipt({
                no_invoice: trx.no_invoice,
                kasir: trx.nama_karyawan || 'Kasir',
                payment_type: trx.payment_type || 'cash',
                total_harga: Number(trx.total_harga),
                items: trx.items || [],
            }, 0);
        } catch (err) {
            showToast(err.message, 'error');
        }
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
                user_id: Number(document.getElementById('posMemberId')?.value || 0) || null,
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
            await this.loadShift();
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