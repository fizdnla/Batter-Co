// public/assets/js/store.js

const StoreApp = {
    kategoriList: [],
    produkList: [],
    wishlistIds: new Set(),
    userReviews: new Set(),
    selectedKategori: '',
    selectedTipe: '',
    searchQuery: '',
    onlyWishlist: false,
    bestSellerOnly: false,

    async init() {
        await Auth.init();

        if (document.getElementById('catalogGrid')) {
            await this.initCatalogPage();
        }

        if (document.getElementById('cartContainer')) {
            if (!Auth.user || Auth.user.role !== 'pelanggan') {
                window.location.href = `${PUBLIC_BASE}/login.html`;
                return;
            }
            await this.loadCartPage();
        }

        if (document.getElementById('ordersContainer')) {
            if (!Auth.user || Auth.user.role !== 'pelanggan') {
                window.location.href = `${PUBLIC_BASE}/login.html`;
                return;
            }
            await this.loadOrdersPage();
        }
    },

    // ================= HALAMAN KATALOG (menu.html) =================
    async initCatalogPage() {
        await this.loadCategories();

        if (Auth.user && Auth.user.role === 'pelanggan') {
            await this.loadWishlistIds();
            const btnWishFilter = document.getElementById('btnFilterWishlist');
            if (btnWishFilter) {
                btnWishFilter.style.display = 'inline-flex';
                btnWishFilter.addEventListener('click', () => {
                    this.onlyWishlist = !this.onlyWishlist;
                    btnWishFilter.classList.toggle('active', this.onlyWishlist);
                    this.renderProducts();
                });
            }
        }

        const searchInput = document.getElementById('searchInput');
        if (searchInput) {
            let timer;
            searchInput.addEventListener('input', (e) => {
                clearTimeout(timer);
                timer = setTimeout(() => {
                    this.searchQuery = e.target.value.trim();
                    this.loadProducts();
                }, 280);
            });
        }

        const tipeSelect = document.getElementById('tipeFilter');
        if (tipeSelect) {
            tipeSelect.addEventListener('change', (e) => {
                this.selectedTipe = e.target.value;
                this.loadProducts();
            });
        }

        await this.loadProducts();
    },

    async loadCategories() {
        const pillWrap = document.getElementById('categoryPills');
        if (!pillWrap) return;

        try {
            const res = await apiRequest('/kategori/index.php');
            this.kategoriList = res.data || [];

            let html = `
                <button class="pill-btn active" data-id="">Semua Menu</button>
                <button type="button" class="pill-btn" id="btnBestSeller" aria-pressed="false">Best Seller</button>
            `;
            this.kategoriList.forEach((k) => {
                html += `<button class="pill-btn" data-id="${k.id}">${escapeHtml(k.nama_kategori)}</button>`;
            });
            pillWrap.innerHTML = html;

            const categoryButtons = pillWrap.querySelectorAll('.pill-btn[data-id]');
            categoryButtons.forEach((btn) => {
                btn.addEventListener('click', () => {
                    categoryButtons.forEach((categoryButton) => categoryButton.classList.remove('active'));
                    btn.classList.add('active');
                    this.selectedKategori = btn.dataset.id;
                    this.loadProducts();
                });
            });

            const bestSellerButton = document.getElementById('btnBestSeller');
            bestSellerButton.addEventListener('click', () => {
                this.bestSellerOnly = !this.bestSellerOnly;
                bestSellerButton.classList.toggle('active', this.bestSellerOnly);
                bestSellerButton.setAttribute('aria-pressed', String(this.bestSellerOnly));
                this.loadProducts();
            });
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async loadWishlistIds() {
        try {
            const res = await apiRequest('/cx/wishlist.php');
            this.wishlistIds = new Set((res.data || []).map((w) => Number(w.produk_id)));
        } catch {
            this.wishlistIds = new Set();
        }
    },

    async loadProducts() {
        const grid = document.getElementById('catalogGrid');
        if (!grid) return;
        grid.innerHTML = `<div class="empty-state">Memuat katalog menu...</div>`;

        try {
            const params = new URLSearchParams();
            if (this.selectedKategori) params.set('kategori_id', this.selectedKategori);
            if (this.selectedTipe) params.set('tipe', this.selectedTipe);
            if (this.searchQuery) params.set('search', this.searchQuery);
            if (this.bestSellerOnly) params.set('best_seller', '1');

            const res = await apiRequest(`/produk/index.php?${params.toString()}`);
            this.produkList = res.data || [];
            this.renderProducts();
        } catch (err) {
            grid.innerHTML = `<div class="empty-state">${escapeHtml(err.message)}</div>`;
        }
    },

    renderProducts() {
        const grid = document.getElementById('catalogGrid');
        if (!grid) return;

        let list = this.produkList;
        if (this.onlyWishlist) {
            list = list.filter((p) => this.wishlistIds.has(Number(p.id)));
        }

        if (list.length === 0) {
            const message = this.bestSellerOnly
                ? 'Tidak ada menu best seller yang cocok dengan filter ini.'
                : 'Menu tidak ditemukan.';
            grid.innerHTML = `<div class="empty-state" style="grid-column:1/-1;">${message}</div>`;
            return;
        }

        grid.innerHTML = list
            .map((p) => {
                const isReady = p.tipe === 'ready_stock';
                const habis = isReady && Number(p.stok_ready) <= 0;
                const isWish = this.wishlistIds.has(Number(p.id));
                const isLogoPlaceholder = !p.gambar_url;
                const ratingLabel = Number(p.total_ulasan) > 0 ? `★ ${p.avg_rating} (${p.total_ulasan})` : 'Belum ada ulasan';
                const bestSellerBadge = this.bestSellerOnly ? '<span class="best-seller-badge">Best Seller</span>' : '';

                return `
                <div class="product-card">
                    <div class="product-img-wrap">
                        <img class="${isLogoPlaceholder ? 'logo-placeholder' : ''}" src="${getImageUrl(p.gambar_url)}" alt="${escapeHtml(p.nama_produk)}" onerror="this.onerror=null;this.classList.add('logo-placeholder');this.src='${FALLBACK_IMG}'">
                        ${bestSellerBadge}
                        <button class="wishlist-float ${isWish ? 'active' : ''}" onclick="StoreApp.toggleWishlist(${p.id})" title="Simpan ke Wishlist">♥</button>
                    </div>
                    <div class="product-body">
                        <div class="product-meta">
                            <span class="category-tag">${escapeHtml(p.nama_kategori)}</span>
                            <span class="badge ${isReady ? 'badge-ready' : 'badge-po'}">
                                ${isReady ? 'Ready Stock' : 'Pre-Order'}
                            </span>
                        </div>
                        <div class="product-title" onclick="StoreApp.openProductModal(${p.id})">${escapeHtml(p.nama_produk)}</div>
                        <div class="product-desc">${escapeHtml(p.deskripsi || '')}</div>
                        <div class="product-footer">
                            <div class="price-stock-row">
                                <span class="price-text">${formatRupiah(p.harga)}</span>
                                <span class="stock-text">
                                    ${isReady ? (habis ? 'Stok Habis' : '') : 'Made to Order'}
                                </span>
                            </div>
                            <div style="display:flex;justify-content:space-between;align-items:center;gap:0.5rem;">
                                <small style="color:var(--text-secondary);">${ratingLabel}</small>
                                <button class="btn btn-primary btn-sm" ${habis ? 'disabled' : ''} onclick="StoreApp.addToCart(${p.id})">
                                    ${habis ? 'Habis' : '+ Keranjang'}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>`;
            })
            .join('');
    },

    async toggleWishlist(produkId) {
        if (!Auth.user) {
            showToast('Silakan login sebagai pelanggan untuk menggunakan wishlist.', 'error');
            return;
        }
        if (Auth.user.role !== 'pelanggan') {
            showToast('Wishlist hanya tersedia untuk akun pelanggan.', 'error');
            return;
        }

        try {
            const res = await apiRequest('/cx/wishlist.php', {
                method: 'POST',
                body: { produk_id: produkId },
            });
            if (res.data.wishlisted) {
                this.wishlistIds.add(Number(produkId));
            } else {
                this.wishlistIds.delete(Number(produkId));
            }
            showToast(res.message, 'success');
            this.renderProducts();
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async addToCart(produkId, qty = 1) {
        if (!Auth.user) {
            window.location.href = `${PUBLIC_BASE}/login.html`;
            return;
        }
        if (Auth.user.role !== 'pelanggan') {
            showToast('Gunakan halaman Kasir POS untuk transaksi staf.', 'error');
            return;
        }

        try {
            const res = await apiRequest('/keranjang/add.php', {
                method: 'POST',
                body: { produk_id: produkId, qty },
            });
            showToast(res.message, 'success');
            Auth.updateCartBadge();
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async openProductModal(produkId) {
        const modal = document.getElementById('productDetailModal');
        const body = document.getElementById('productModalBody');
        if (!modal || !body) return;

        modal.classList.add('open');
        body.innerHTML = `<p>Memuat detail produk...</p>`;

        try {
            const res = await apiRequest(`/produk/detail.php?id=${produkId}`);
            const p = res.data;
            const isReady = p.tipe === 'ready_stock';
            const habis = isReady && Number(p.stok_ready) <= 0;
            const galleryImages =
                p.tipe === 'pre_order' && Array.isArray(p.gambar_galeri) && p.gambar_galeri.length > 0
                    ? p.gambar_galeri
                    : [{ gambar_url: p.gambar_url }];
            const firstGalleryImage = galleryImages[0];
            const galleryHtml = `
                <div class="product-gallery" data-product-gallery>
                    <img
                        class="product-gallery-image ${firstGalleryImage.gambar_url ? '' : 'logo-placeholder'}"
                        data-gallery-image
                        src="${escapeHtml(getImageUrl(firstGalleryImage.gambar_url))}"
                        alt="${escapeHtml(p.nama_produk)}"
                        onerror="this.onerror=null;this.classList.add('logo-placeholder');this.src='${FALLBACK_IMG}'"
                    >
                    ${
                        galleryImages.length > 1
                            ? `
                        <button type="button" class="product-gallery-control product-gallery-prev" data-gallery-prev aria-label="Gambar sebelumnya">‹</button>
                        <button type="button" class="product-gallery-control product-gallery-next" data-gallery-next aria-label="Gambar berikutnya">›</button>
                        <div class="product-gallery-footer">
                            <div class="product-gallery-dots">
                                ${galleryImages
                                    .map(
                                        (_, index) => `
                                    <button
                                        type="button"
                                        class="product-gallery-dot ${index === 0 ? 'active' : ''}"
                                        data-gallery-dot="${index}"
                                        aria-label="Tampilkan gambar ${index + 1}"
                                        aria-pressed="${index === 0 ? 'true' : 'false'}"
                                    ></button>`
                                    )
                                    .join('')}
                            </div>
                            <span class="product-gallery-counter" data-gallery-counter>1 / ${galleryImages.length}</span>
                        </div>`
                            : ''
                    }
                </div>
            `;

            const ulasanHtml =
                p.ulasan && p.ulasan.length > 0
                    ? p.ulasan
                          .map(
                              (u) => `
                        <div style="padding:0.65rem 0;border-bottom:1px solid var(--border);">
                            <div style="display:flex;justify-content:space-between;">
                                <strong>${escapeHtml(u.nama_pelanggan)}</strong>
                                <span style="color:var(--gold);font-weight:700;">${'★'.repeat(Number(u.rating))}</span>
                            </div>
                            <p style="font-size:0.88rem;color:var(--text-secondary);margin-top:0.2rem;">${escapeHtml(u.komentar || 'Tidak ada komentar.')}</p>
                        </div>`
                          )
                          .join('')
                    : `<p style="font-size:0.88rem;color:var(--text-secondary);">Belum ada ulasan untuk produk ini.</p>`;

            body.innerHTML = `
                ${galleryHtml}
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.4rem;">
                    <span class="category-tag">${escapeHtml(p.nama_kategori)}</span>
                    <span class="badge ${isReady ? 'badge-ready' : 'badge-po'}">${isReady ? 'Ready Stock' : 'Pre-Order'}</span>
                </div>
                <h3 style="margin-bottom:0.4rem;">${escapeHtml(p.nama_produk)}</h3>
                <p style="color:var(--text-secondary);font-size:0.92rem;margin-bottom:0.85rem;">${escapeHtml(p.deskripsi || '')}</p>
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;">
                    <strong style="font-size:1.2rem;color:var(--accent);">${formatRupiah(p.harga)}</strong>
                    <span>${isReady ? (habis ? 'Stok Habis' : '') : 'Made to Order'}</span>
                </div>
                <button class="btn btn-primary btn-block" ${habis ? 'disabled' : ''} onclick="StoreApp.addToCart(${p.id})">
                    ${habis ? 'Stok Habis' : '+ Tambah ke Keranjang'}
                </button>
                <hr style="border:none;border-top:1px solid var(--border);margin:1.25rem 0;">
                <h4 style="margin-bottom:0.5rem;">Ulasan Pelanggan (${p.total_ulasan})</h4>
                ${ulasanHtml}
            `;

            if (galleryImages.length > 1) {
                const gallery = body.querySelector('[data-product-gallery]');
                const image = gallery.querySelector('[data-gallery-image]');
                const dots = Array.from(gallery.querySelectorAll('[data-gallery-dot]'));
                const counter = gallery.querySelector('[data-gallery-counter]');
                let activeIndex = 0;

                const showSlide = (index) => {
                    activeIndex = (index + galleryImages.length) % galleryImages.length;
                    const activeImage = galleryImages[activeIndex];
                    image.src = getImageUrl(activeImage.gambar_url);
                    image.classList.toggle('logo-placeholder', !activeImage.gambar_url);
                    dots.forEach((dot, dotIndex) => {
                        const isActive = dotIndex === activeIndex;
                        dot.classList.toggle('active', isActive);
                        dot.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                    });
                    counter.textContent = `${activeIndex + 1} / ${galleryImages.length}`;
                };

                gallery.querySelector('[data-gallery-prev]').addEventListener('click', () => showSlide(activeIndex - 1));
                gallery.querySelector('[data-gallery-next]').addEventListener('click', () => showSlide(activeIndex + 1));
                dots.forEach((dot) => {
                    dot.addEventListener('click', () => showSlide(Number(dot.dataset.galleryDot)));
                });
            }
        } catch (err) {
            body.innerHTML = `<p>${escapeHtml(err.message)}</p>`;
        }
    },

    // ================= HALAMAN KERANJANG (keranjang.html) =================
    async loadCartPage() {
        const container = document.getElementById('cartContainer');
        if (!container) return;

        try {
            const res = await apiRequest('/keranjang/index.php');
            const cart = res.data;

            if (!cart.items || cart.items.length === 0) {
                container.innerHTML = `
                    <div class="card empty-state" style="grid-column:1/-1;">
                        <h3>Keranjang Belanja Kosong</h3>
                        <p style="margin:0.5rem 0 1rem;">Yuk pilih roti, pastry, atau kue favoritmu terlebih dahulu.</p>
                        <a href="${PUBLIC_BASE}/menu.html" class="btn btn-primary">Lihat Katalog Menu</a>
                    </div>`;
                return;
            }

            const itemsHtml = cart.items
                .map(
                    (item) => {
                    const isLogoPlaceholder = !item.gambar_url;
                    return `
                <div class="cart-item">
                    <img class="${isLogoPlaceholder ? 'logo-placeholder' : ''}" src="${getImageUrl(item.gambar_url)}" alt="${escapeHtml(item.nama_produk)}" onerror="this.onerror=null;this.classList.add('logo-placeholder');this.src='${FALLBACK_IMG}'">
                    <div style="flex:1;">
                        <div style="display:flex;justify-content:space-between;gap:0.5rem;">
                            <strong>${escapeHtml(item.nama_produk)}</strong>
                            <strong style="color:var(--accent);">${formatRupiah(item.subtotal)}</strong>
                        </div>
                        <small style="color:var(--text-secondary);">
                            ${formatRupiah(item.harga)} / item • ${item.tipe === 'ready_stock' ? 'Ready Stock' : 'Pre-Order'}
                        </small>
                        <div class="form-group" style="margin:0.55rem 0 0;">
                            <label for="cartNote${item.produk_id}" style="font-size:0.78rem;">Catatan khusus item</label>
                            <input
                                type="text"
                                id="cartNote${item.produk_id}"
                                class="form-control"
                                value="${escapeHtml(item.catatan_khusus || '')}"
                                onchange="StoreApp.updateCartNote(${item.produk_id}, this.value)"
                                placeholder="Contoh: tuliskan Happy Birthday..."
                            >
                        </div>
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-top:0.55rem;gap:0.5rem;flex-wrap:wrap;">
                            <div class="qty-stepper">
                                <button type="button" onclick="StoreApp.updateCartQty(${item.produk_id}, ${item.qty - 1})">-</button>
                                <span>${item.qty}</span>
                                <button type="button" onclick="StoreApp.updateCartQty(${item.produk_id}, ${item.qty + 1})">+</button>
                            </div>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="StoreApp.removeCartItem(${item.produk_id})">Hapus</button>
                        </div>
                    </div>
                </div>`;
                    }
                )
                .join('');

            container.innerHTML = `
                <div class="card">
                    <h3 style="margin-bottom:0.75rem;">Item Belanja (${cart.total_qty} pcs)</h3>
                    ${itemsHtml}
                </div>
                <div class="card">
                    <h3 style="margin-bottom:1rem;">Ringkasan Checkout</h3>
                    <div class="form-group">
                        <label for="checkoutRecipient">Nama Penerima</label>
                        <input type="text" id="checkoutRecipient" class="form-control" maxlength="255" required value="${escapeHtml(Auth.user?.nama || '')}">
                    </div>
                    <div class="form-group">
                        <label for="checkoutPhone">Nomor Telepon Penerima</label>
                        <input type="tel" id="checkoutPhone" class="form-control" maxlength="20" required value="${escapeHtml(Auth.user?.no_telp || '')}">
                    </div>
                    <div class="form-group">
                        <label for="checkoutFulfillment">Penerimaan Pesanan</label>
                        <select id="checkoutFulfillment" class="form-control" onchange="StoreApp.toggleDeliveryAddress()">
                            <option value="diantar">Diantar</option>
                            <option value="diambil">Diambil di toko</option>
                        </select>
                    </div>
                    <div class="form-group" id="checkoutAddressGroup">
                        <label for="checkoutAddress">Alamat Pengiriman</label>
                        <textarea id="checkoutAddress" class="form-control" rows="3" required placeholder="Alamat lengkap pengiriman">${escapeHtml(Auth.user?.alamat_default || '')}</textarea>
                    </div>
                    <div class="form-group">
                        <strong>Pembayaran aman melalui Midtrans</strong>
                        <p style="font-size:0.86rem;color:var(--text-secondary);margin-top:0.25rem;">
                            Pilih metode pembayaran yang tersedia setelah diarahkan ke halaman Midtrans.
                        </p>
                    </div>
                    <div class="form-group">
                        <label for="checkoutCatatan">Catatan Pesanan / Pengiriman (Opsional)</label>
                        <textarea id="checkoutCatatan" class="form-control" rows="3" placeholder="Contoh: Ambil jam 4 sore / tulisan ucapan di kue..."></textarea>
                    </div>
                    <div style="display:flex;justify-content:space-between;font-size:1.1rem;font-weight:800;margin:1rem 0;padding-top:0.75rem;border-top:1px solid var(--border);">
                        <span>Total Bayar</span>
                        <span style="color:var(--accent);">${formatRupiah(cart.total_harga)}</span>
                    </div>
                    <button type="button" id="btnCheckoutOnline" class="btn btn-primary btn-block" onclick="StoreApp.submitCheckout()">
                        Buat Pesanan Sekarang
                    </button>
                </div>
            `;
        } catch (err) {
            container.innerHTML = `<div class="card empty-state">${escapeHtml(err.message)}</div>`;
        }
    },

    toggleDeliveryAddress() {
        const isDelivery = document.getElementById('checkoutFulfillment')?.value !== 'diambil';
        const addressGroup = document.getElementById('checkoutAddressGroup');
        const address = document.getElementById('checkoutAddress');
        if (addressGroup) addressGroup.style.display = isDelivery ? '' : 'none';
        if (address) address.required = isDelivery;
    },

    async updateCartQty(produkId, newQty) {
        try {
            await apiRequest('/keranjang/update.php', {
                method: 'POST',
                body: { produk_id: produkId, qty: newQty },
            });
            Auth.updateCartBadge();
            await this.loadCartPage();
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async updateCartNote(produkId, catatanKhusus) {
        try {
            await apiRequest('/keranjang/update.php', {
                method: 'POST',
                body: { produk_id: produkId, qty: null, catatan_khusus: catatanKhusus },
            });
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async removeCartItem(produkId) {
        try {
            await apiRequest('/keranjang/remove.php', {
                method: 'POST',
                body: { produk_id: produkId },
            });
            showToast('Item dihapus dari keranjang.', 'success');
            Auth.updateCartBadge();
            await this.loadCartPage();
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async submitCheckout() {
        const btn = document.getElementById('btnCheckoutOnline');
        const catatanPesanan = document.getElementById('checkoutCatatan')?.value || '';
        const catatanItem = {};
        document.querySelectorAll('[id^="cartNote"]').forEach((input) => {
            const match = input.id.match(/^cartNote(\d+)$/);
            if (match) catatanItem[Number(match[1])] = input.value.trim();
        });

        if (btn) btn.disabled = true;
        try {
            const res = await apiRequest('/pesanan/checkout_online.php', {
                method: 'POST',
                body: {
                    nama_penerima: document.getElementById('checkoutRecipient')?.value.trim() || '',
                    telp_penerima: document.getElementById('checkoutPhone')?.value.trim() || '',
                    metode_penerimaan: document.getElementById('checkoutFulfillment')?.value || 'diantar',
                    alamat_pengiriman: document.getElementById('checkoutAddress')?.value.trim() || '',
                    catatan_pesanan: catatanPesanan,
                    catatan_item: catatanItem,
                },
            });
            if (!res.data?.payment_url) {
                throw new Error('Tautan pembayaran Midtrans tidak tersedia. Hubungi pengelola toko.');
            }
            window.location.assign(res.data.payment_url);
        } catch (err) {
            showToast(err.message, 'error');
            if (btn) btn.disabled = false;
        }
    },

    // ================= HALAMAN RIWAYAT PESANAN (pesanan.html) =================
    async loadOrdersPage() {
        const container = document.getElementById('ordersContainer');
        if (!container) return;

        const query = new URLSearchParams(window.location.search);
        if (query.get('payment') === 'return') {
            showToast('Pembayaran sedang diverifikasi. Status pesanan akan diperbarui setelah konfirmasi Midtrans.', 'info');
            window.history.replaceState({}, document.title, window.location.pathname);
        }

        try {
            const [ordersRes, reviewsRes] = await Promise.all([
                apiRequest('/pesanan/index.php'),
                apiRequest('/cx/ulasan.php'),
            ]);

            const orders = ordersRes.data || [];
            this.userReviews = new Set(
                (reviewsRes.data || []).map((r) => `${r.pesanan_id}_${r.produk_id}`)
            );

            if (orders.length === 0) {
                container.innerHTML = `
                    <div class="card empty-state">
                        <h3>Belum Ada Riwayat Pesanan</h3>
                        <p style="margin:0.5rem 0 1rem;">Pesanan online yang Anda buat akan muncul di sini.</p>
                        <a href="${PUBLIC_BASE}/menu.html" class="btn btn-primary">Mulai Belanja</a>
                    </div>`;
                return;
            }

            container.innerHTML = orders
                .map((ord) => {
                    const badgeMap = {
                        menunggu_pembayaran: ord.status_bayar === 'settlement'
                            ? ['badge-pending', 'Menunggu Diproses']
                            : ['badge-pending', 'Menunggu Pembayaran'],
                        diproses: ['badge-process', 'Diproses'],
                        dikirim: ['badge-process', 'Dikirim'],
                        selesai: ['badge-done', 'Selesai'],
                        dibatalkan: ['badge-cancel', 'Dibatalkan'],
                    };
                    const [badgeCls, statusText] = badgeMap[ord.status_pesanan] || ['badge-pending', ord.status_pesanan];

                    const itemsHtml = (ord.items || [])
                        .map((it) => {
                            const reviewKey = `${ord.id}_${it.produk_id}`;
                            const alreadyReviewed = this.userReviews.has(reviewKey);
                            const reviewBtn =
                                ord.status_pesanan === 'selesai'
                                    ? alreadyReviewed
                                        ? `<span class="badge badge-done">Sudah Diulas</span>`
                                        : `<button class="btn btn-outline btn-sm" onclick="StoreApp.openReviewModal(${ord.id}, ${it.produk_id}, '${escapeHtml(it.nama_produk)}')">Beri Ulasan</button>`
                                    : '';

                            return `
                            <div style="display:flex;justify-content:space-between;align-items:center;padding:0.5rem 0;border-bottom:1px solid var(--border);gap:0.75rem;flex-wrap:wrap;">
                                <div>
                                    <strong>${escapeHtml(it.nama_produk)}</strong>
                                    <div style="font-size:0.84rem;color:var(--text-secondary);">
                                        ${it.qty} x ${formatRupiah(it.harga_satuan_saat_beli)}
                                                ${it.catatan_khusus ? `<br><em>Catatan: ${escapeHtml(it.catatan_khusus)}</em>` : ''}
                                    </div>
                                </div>
                                <div style="display:flex;align-items:center;gap:0.75rem;">
                                    <strong>${formatRupiah(it.subtotal)}</strong>
                                    ${reviewBtn}
                                </div>
                            </div>`;
                        })
                        .join('');

                    const actionButtons = [
                        ord.status_pesanan === 'menunggu_pembayaran' && ord.status_bayar === 'pending' && ord.payment_url
                            ? `<a class="btn btn-primary btn-sm" href="${escapeHtml(ord.payment_url)}">Lanjutkan Pembayaran</a>`
                            : '',
                        ord.status_pesanan === 'menunggu_pembayaran' && ord.status_bayar !== 'settlement'
                            ? `<button class="btn btn-danger btn-sm" onclick="StoreApp.updateOrderStatus(${ord.id}, 'dibatalkan')">Batalkan Pesanan</button>`
                            : '',
                    ].join('');
                    const paymentLabels = {
                        pending: 'Belum dibayar',
                        settlement: 'Pembayaran terkonfirmasi',
                        expire: 'Pembayaran kedaluwarsa',
                        cancel: 'Pembayaran dibatalkan',
                        refund: 'Pembayaran dikembalikan',
                    };
                    const fulfillmentLabel = ord.metode_penerimaan === 'diambil' ? 'Diambil di toko' : 'Diantar';
                    const orderProgress = {
                        menunggu_pembayaran: ord.status_bayar === 'settlement'
                            ? 'Pembayaran sudah terkonfirmasi. Pesanan menunggu admin/kasir untuk mulai diproses.'
                            : 'Selesaikan pembayaran agar toko dapat mulai memproses pesanan.',
                        diproses: 'Pesanan sedang disiapkan oleh toko.',
                        dikirim: 'Pesanan sudah dikirim.',
                        selesai: 'Pesanan selesai. Terima kasih sudah berbelanja!',
                        dibatalkan: 'Pesanan dibatalkan.',
                    }[ord.status_pesanan];

                    return `
                    <div class="card" style="margin-bottom:1rem;">
                        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.5rem;padding-bottom:0.75rem;border-bottom:1px solid var(--border);">
                            <div>
                                <strong>${escapeHtml(ord.no_invoice)}</strong>
                                <div style="font-size:0.82rem;color:var(--text-secondary);">${formatTanggal(ord.tgl_pesanan)} • Metode: ${escapeHtml((ord.payment_type || '-').toUpperCase())} • Pembayaran: ${paymentLabels[ord.status_bayar] || escapeHtml(ord.status_bayar || '-')}</div>
                            </div>
                            <span class="badge ${badgeCls}">${statusText}</span>
                        </div>
                        <div style="margin:0.5rem 0;">${itemsHtml}</div>
                        ${ord.nama_penerima || ord.telp_penerima || ord.alamat_pengiriman ? `<div style="font-size:0.85rem;color:var(--text-secondary);margin-top:0.5rem;"><strong>Detail penerimaan (${fulfillmentLabel}):</strong> ${escapeHtml(ord.nama_penerima || '-')} · ${escapeHtml(ord.telp_penerima || '-')}${ord.alamat_pengiriman ? `<br>${escapeHtml(ord.alamat_pengiriman)}` : ''}</div>` : ''}
                        <p style="font-size:0.88rem;margin-top:0.6rem;"><strong>Status pesanan:</strong> ${escapeHtml(orderProgress || '')}</p>
                        ${ord.catatan_pesanan ? `<p style="font-size:0.85rem;color:var(--text-secondary);margin-top:0.5rem;">Catatan: ${escapeHtml(ord.catatan_pesanan)}</p>` : ''}
                        ${ord.alasan_batal ? `<p style="font-size:0.85rem;color:var(--danger);margin-top:0.5rem;">Alasan Batal: ${escapeHtml(ord.alasan_batal)}</p>` : ''}
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:0.85rem;flex-wrap:wrap;gap:0.5rem;">
                            <div style="display:flex;gap:0.5rem;">${actionButtons}</div>
                            <div style="font-size:1.05rem;font-weight:800;">Total: <span style="color:var(--accent);">${formatRupiah(ord.total_harga)}</span></div>
                        </div>
                    </div>`;
                })
                .join('');
        } catch (err) {
            container.innerHTML = `<div class="card empty-state">${escapeHtml(err.message)}</div>`;
        }
    },

    async updateOrderStatus(pesananId, statusBaru, alasanBatal = '') {
        if (statusBaru === 'dibatalkan' && !alasanBatal) {
            const modal = document.getElementById('cancelOrderModal');
            if (modal) {
                document.getElementById('cancelPesananId').value = pesananId;
                document.getElementById('cancelReason').value = '';
                modal.classList.add('open');
                return;
            }
        }
        try {
            const res = await apiRequest('/pesanan/status.php', {
                method: 'POST',
                body: {
                    pesanan_id: pesananId,
                    status_pesanan: statusBaru,
                    alasan_batal: alasanBatal,
                },
            });
            showToast(res.message, 'success');
            await this.loadOrdersPage();
        } catch (err) {
            showToast(err.message, 'error');
        }
    },

    async submitCancelOrder(e) {
        e.preventDefault();
        const pesananId = Number(document.getElementById('cancelPesananId').value);
        const alasan = document.getElementById('cancelReason').value.trim();
        if (!pesananId || !alasan) return;
        document.getElementById('cancelOrderModal').classList.remove('open');
        await this.updateOrderStatus(pesananId, 'dibatalkan', alasan);
    },

    openReviewModal(pesananId, produkId, namaProduk) {
        const modal = document.getElementById('reviewModal');
        if (!modal) return;
        document.getElementById('revPesananId').value = pesananId;
        document.getElementById('revProdukId').value = produkId;
        document.getElementById('revProductName').textContent = namaProduk;
        document.getElementById('revRating').value = '5';
        document.getElementById('revKomentar').value = '';
        modal.classList.add('open');
    },

    async submitReview(e) {
        e.preventDefault();
        const pesananId = Number(document.getElementById('revPesananId').value);
        const produkId = Number(document.getElementById('revProdukId').value);
        const rating = Number(document.getElementById('revRating').value);
        const komentar = document.getElementById('revKomentar').value;

        try {
            const res = await apiRequest('/cx/ulasan.php', {
                method: 'POST',
                body: { pesanan_id: pesananId, produk_id: produkId, rating, komentar },
            });
            showToast(res.message, 'success');
            document.getElementById('reviewModal').classList.remove('open');
            await this.loadOrdersPage();
        } catch (err) {
            showToast(err.message, 'error');
        }
    },
};

document.addEventListener('DOMContentLoaded', () => {
    StoreApp.init();
});