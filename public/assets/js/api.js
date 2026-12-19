// public/assets/js/api.js

const APP_BASE = '/Batter-Co';
const API_BASE = `${APP_BASE}/api`;
const PUBLIC_BASE = `${APP_BASE}/public`;

const FALLBACK_IMG = `${PUBLIC_BASE}/assets/img/batter-co-logo.png`;

async function apiRequest(endpoint, options = {}) {
    const url = endpoint.startsWith('http') ? endpoint : `${API_BASE}${endpoint}`;
    const config = {
        method: options.method || 'GET',
        credentials: 'same-origin',
        headers: { ...(options.headers || {}) },
    };

    if (options.body !== undefined && options.body !== null) {
        if (options.body instanceof FormData) {
            config.body = options.body;
        } else if (typeof options.body === 'object') {
            config.headers['Content-Type'] = 'application/json';
            config.body = JSON.stringify(options.body);
        } else {
            config.body = options.body;
        }
    }

    const response = await fetch(url, config);
    const text = await response.text();

    let result;
    try {
        result = JSON.parse(text);
    } catch {
        throw new Error('Respons server tidak valid: ' + text.slice(0, 120));
    }

    if (!response.ok || result.success === false) {
        const err = new Error(result.message || `HTTP Error ${response.status}`);
        err.status = response.status;
        err.data = result.data || null;
        throw err;
    }

    return result;
}

function formatRupiah(angka) {
    const num = Number(angka) || 0;
    return 'Rp ' + num.toLocaleString('id-ID');
}

function formatTanggal(dateStr) {
    if (!dateStr) return '-';
    const d = new Date(dateStr.replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return dateStr;
    return d.toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

function getImageUrl(gambarUrl) {
    if (!gambarUrl) return FALLBACK_IMG;
    if (gambarUrl.startsWith('http') || gambarUrl.startsWith('data:')) return gambarUrl;
    return `${PUBLIC_BASE}/${gambarUrl.replace(/^\/+/, '')}`;
}

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    const map = {
        '&': '\x26amp;',
        '<': '\x26lt;',
        '>': '\x26gt;',
        '"': '\x26quot;',
        "'": '\x26#039;',
    };
    return String(str).replace(/[&<>"']/g, (char) => map[char]);
}

function showToast(message, type = 'info') {
    let container = document.getElementById('toastContainer');
    if (!container) {
        container = document.createElement('div');
        container.id = 'toastContainer';
        container.className = 'toast-container';
        document.body.appendChild(container);
    }

    const toast = document.createElement('div');
    toast.className = `toast ${type}`;
    toast.textContent = message;
    container.appendChild(toast);

    setTimeout(() => {
        toast.remove();
    }, 3400);
}