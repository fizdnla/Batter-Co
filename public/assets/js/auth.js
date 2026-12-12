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
        const navArea = document.getElementById('navAuthArea');
        if (!navArea) return;

        if (!this.user) {
            navArea.innerHTML = `
                <a href="${PUBLIC_BASE}/login.html" class="btn btn-primary btn-sm">Masuk / Daftar</a>
            `;
            return;
        }

        let roleShortcuts = '';
        if (this.user.role === 'admin') {
            roleShortcuts = `
                <a href="${PUBLIC_BASE}/admin/dashboard.html" class="nav-link">Dashboard Admin</a>
                <a href="${PUBLIC_BASE}/pos/pesanan-online.html" class="nav-link">Pesanan Online</a>
                <a href="${PUBLIC_BASE}/pos/kasir.html" class="nav-link">Kasir POS</a>
                <a href="${PUBLIC_BASE}/index.html" class="nav-link">Lihat Toko</a>
            `;
        } else if (this.user.role === 'karyawan') {
            roleShortcuts = `
                <a href="${PUBLIC_BASE}/pos/pesanan-online.html" class="nav-link">Pesanan Online</a>
                <a href="${PUBLIC_BASE}/pos/kasir.html" class="nav-link">Kasir POS</a>
                <a href="${PUBLIC_BASE}/index.html" class="nav-link">Lihat Toko</a>
            `;
        } else {
            roleShortcuts = `
                <a href="${PUBLIC_BASE}/keranjang.html" class="nav-link">
                    Keranjang <span class="badge-count" id="navCartBadge">0</span>
                </a>
                <a href="${PUBLIC_BASE}/pesanan.html" class="nav-link">Pesanan Saya</a>
                <a href="${PUBLIC_BASE}/profil.html" class="nav-link">Profil</a>
            `;
        }

        navArea.innerHTML = `
            ${roleShortcuts}
            <span class="nav-link" style="cursor:default;">Halo, <strong>${escapeHtml(this.user.nama.split(' ')[0])}</strong></span>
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