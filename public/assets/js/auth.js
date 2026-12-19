// public/assets/js/auth.js

const Auth = {
    user: null,
    loaded: false,

    async init(options = {}) {
        try {
            const res = await apiRequest('/auth/me.php');
            this.user = res.data?.authenticated ? res.data.user : null;
        } catch {
            this.user = null;
        } finally {
            this.loaded = true;
        }

        if (options.requireRoles) {
            const allowed = Array.isArray(options.requireRoles)
                ? options.requireRoles
                : [options.requireRoles];

            if (!this.user) {
                window.location.href = `${PUBLIC_BASE}/login.html`;
                return null;
            }

            if (!allowed.includes(this.user.role)) {
                this.redirectByRole(this.user.role);
                return null;
            }
        }

        this.renderNavbar();
        return this.user;
    },

    redirectByRole(role) {
        if (role === 'admin') {
            window.location.href = `${PUBLIC_BASE}/admin/dashboard.html`;
        } else if (role === 'karyawan') {
            window.location.href = `${PUBLIC_BASE}/pos/kasir.html`;
        } else {
            window.location.href = `${PUBLIC_BASE}/index.html`;
        }
    },

    renderNavbar() {
        this.renderAdminSidebar();

        const isAdminPage = document.body.classList.contains('admin-page');
        if (isAdminPage) {
            document.querySelectorAll('body.admin-page > .navbar').forEach((navbar) => navbar.remove());
        }

        const navArea = document.getElementById('navAuthArea');
        if (!this.user) {
            if (!navArea) return;
            navArea.innerHTML = `
                <a href="${PUBLIC_BASE}/login.html" class="btn btn-primary btn-sm">Masuk / Daftar</a>
            `;
            return;
        }

        const firstName = escapeHtml(this.user.nama.split(' ')[0]);
        const storeNavbar = navArea?.closest('.store-navbar');
        const isStorePage = Boolean(storeNavbar);
        const isAdminDrawer = document.body.classList.contains('admin-drawer-mode')
            && this.user.role === 'admin';

        if (isAdminPage) {
            const sidebarAuth = document.getElementById('adminSidebarAuthArea');
            if (sidebarAuth) {
                sidebarAuth.innerHTML = `
                    <span class="admin-user-label">Halo, <strong>${firstName}</strong></span>
                    <button type="button" class="btn btn-secondary btn-sm" id="btnLogoutSidebar">Keluar</button>
                `;
                document.getElementById('btnLogoutSidebar').addEventListener('click', () => this.logout());
            }
            if (navArea) navArea.innerHTML = '';
            return;
        }

        if (!navArea) return;

        let roleShortcuts = '';
        if (isStorePage && this.user.role === 'admin') {
            roleShortcuts = `<a href="${PUBLIC_BASE}/admin/dashboard.html" class="btn btn-secondary btn-sm staff-return-link">Kembali ke Admin</a>`;
        } else if (isStorePage && this.user.role === 'karyawan') {
            roleShortcuts = `<a href="${PUBLIC_BASE}/pos/kasir.html" class="btn btn-secondary btn-sm staff-return-link">Kembali ke Kasir</a>`;
        } else if (isStorePage) {
            roleShortcuts = `<a href="${PUBLIC_BASE}/pesanan.html" class="nav-link">Pesanan Saya</a>`;
        } else if (isAdminDrawer) {
            roleShortcuts = `
                <a href="${PUBLIC_BASE}/pos/pesanan-online.html" class="nav-link">Pesanan Online</a>
                <a href="${PUBLIC_BASE}/pos/kasir.html" class="nav-link">Kasir POS</a>
            `;
        } else if (this.user.role === 'karyawan') {
            roleShortcuts = `
                <a href="${PUBLIC_BASE}/pos/pesanan-online.html" class="nav-link">Pesanan Online</a>
                <a href="${PUBLIC_BASE}/pos/kasir.html" class="nav-link">Kasir POS</a>
                <a href="${PUBLIC_BASE}/profil.html" class="nav-link">Profil</a>
                <a href="${PUBLIC_BASE}/index.html" class="nav-link">Lihat Toko</a>
            `;
        } else if (this.user.role === 'admin') {
            roleShortcuts = `
                <a href="${PUBLIC_BASE}/admin/dashboard.html" class="nav-link">Dashboard Admin</a>
                <a href="${PUBLIC_BASE}/pos/pesanan-online.html" class="nav-link">Pesanan Online</a>
                <a href="${PUBLIC_BASE}/pos/kasir.html" class="nav-link">Kasir POS</a>
            `;
        }

        navArea.innerHTML = `
            ${roleShortcuts}
            <span class="nav-link" style="cursor:default;">Halo, <strong>${firstName}</strong></span>
            <button type="button" class="btn btn-secondary btn-sm" id="btnLogoutNav">Keluar</button>
        `;

        const btnLogout = document.getElementById('btnLogoutNav');
        if (btnLogout) {
            btnLogout.addEventListener('click', () => this.logout());
        }

        if (this.user.role === 'pelanggan') {
            this.updateCartBadge();
        }
    },

    renderAdminSidebar() {
        const sidebar = document.getElementById('adminSidebar');
        if (!sidebar) return;

        const toggle = document.getElementById('adminSidebarToggle');
        const backdrop = document.getElementById('adminSidebarBackdrop');
        const isAdmin = this.user?.role === 'admin';
        const drawerMode = document.body.classList.contains('admin-drawer-mode');
        sidebar.hidden = !isAdmin;

        if (toggle) {
            toggle.hidden = !isAdmin;
            toggle.setAttribute('aria-expanded', String(isAdmin && !drawerMode && window.innerWidth > 820));
            toggle.setAttribute('aria-label', 'Buka menu Admin');
        }
        if (backdrop) {
            backdrop.hidden = true;
        }
        document.body.classList.toggle('has-admin-drawer', drawerMode && isAdmin);

        if (!isAdmin) return;

        sidebar.innerHTML = `
            <div class="admin-sidebar-brand">
                <a href="${PUBLIC_BASE}/admin/dashboard.html">Batter <span>& Co.</span><small>Admin</small></a>
            </div>
            <div class="admin-sidebar-title">Menu Utama</div>
            <a href="${PUBLIC_BASE}/admin/dashboard.html" class="admin-nav-item">Dashboard & Pesanan</a>
            <a href="${PUBLIC_BASE}/admin/produk.html" class="admin-nav-item">Kategori & Produk</a>
            <a href="${PUBLIC_BASE}/admin/stok.html" class="admin-nav-item">Manajemen Stok</a>
            <a href="${PUBLIC_BASE}/admin/laporan.html" class="admin-nav-item">Laporan Penjualan</a>
            <a href="${PUBLIC_BASE}/admin/akun.html" class="admin-nav-item">Manajemen Akun</a>
            <a href="${PUBLIC_BASE}/admin/struk.html" class="admin-nav-item">Riwayat & Cetak Struk</a>
            <div class="admin-sidebar-title">Operasional</div>
            <a href="${PUBLIC_BASE}/pos/kasir.html" class="admin-nav-item">Kasir POS</a>
            <a href="${PUBLIC_BASE}/pos/pesanan-online.html" class="admin-nav-item">Pesanan Online</a>
            <div class="admin-sidebar-footer">
                <a href="${PUBLIC_BASE}/profil.html" class="admin-nav-item">Profil Saya</a>
                <a href="${PUBLIC_BASE}/index.html" class="admin-nav-item">Lihat Toko</a>
                <div id="adminSidebarAuthArea"></div>
            </div>
        `;

        const currentPath = window.location.pathname;
        sidebar.querySelectorAll('a.admin-nav-item').forEach((link) => {
            if (new URL(link.href).pathname === currentPath) {
                link.classList.add('active');
                link.setAttribute('aria-current', 'page');
            }
        });

        if (!toggle || toggle.dataset.sidebarBound === 'true') return;

        const setOpen = (open) => {
            document.body.classList.toggle('admin-sidebar-open', open);
            toggle.setAttribute('aria-expanded', String(open));
            toggle.setAttribute('aria-label', open ? 'Tutup menu Admin' : 'Buka menu Admin');
            if (backdrop) backdrop.hidden = !open;
        };

        toggle.dataset.sidebarBound = 'true';
        toggle.addEventListener('click', () => {
            setOpen(!document.body.classList.contains('admin-sidebar-open'));
        });
        if (backdrop) backdrop.addEventListener('click', () => setOpen(false));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') setOpen(false);
        });
        sidebar.addEventListener('click', (event) => {
            if (event.target.closest('a') && (drawerMode || window.innerWidth <= 820)) {
                setOpen(false);
            }
        });
    },

    async updateCartBadge() {
        const badge = document.getElementById('navCartBadge');
        if (!badge || !this.user || this.user.role !== 'pelanggan') return;

        try {
            const res = await apiRequest('/keranjang/index.php');
            badge.textContent = res.data?.total_qty ?? 0;
        } catch {
            badge.textContent = '0';
        }
    },

    async logout() {
        try {
            await apiRequest('/auth/logout.php', { method: 'POST' });
        } finally {
            window.location.href = `${PUBLIC_BASE}/login.html`;
        }
    },
};

const updateStoreNavbarScrollState = () => {
    const isScrolled = window.scrollY > 8;
    document.querySelectorAll('.store-navbar').forEach((navbar) => {
        navbar.classList.toggle('is-scrolled', isScrolled);
    });
};

window.addEventListener('scroll', updateStoreNavbarScrollState, { passive: true });
updateStoreNavbarScrollState();