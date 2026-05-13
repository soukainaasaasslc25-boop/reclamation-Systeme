/**
 * Student ticket UI — shared API helpers (session cookies).
 */
(function (global) {
  const API = '../backend';

  async function fetchJson(url, options = {}) {
    const res = await fetch(url, {
      credentials: 'include',
      headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
      ...options,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.success === false) {
      const err = new Error(data.message || 'Request failed');
      err.status = res.status;
      err.payload = data;
      throw err;
    }
    return data;
  }

  async function requireStudent() {
    const data = await fetchJson(`${API}/auth/me.php`, { method: 'GET' });
    if (!data.data || data.data.role !== 'student') {
      window.location.href = 'index.html';
      return null;
    }
    return data.data;
  }

  async function fetchCategories(type) {
    const data = await fetchJson(`${API}/admin/categories.php?type=${encodeURIComponent(type)}`, {
      method: 'GET',
    });
    return data.data || [];
  }

  function badgeClass(status) {
    const s = String(status || '').replace(/-/g, '_');
    return `badge badge-${s}`;
  }

  function formatDate(iso) {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleString(undefined, {
      year: 'numeric',
      month: 'short',
      day: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
    });
  }

  function fileUrl(filePath) {
    if (!filePath) return '#';
    const clean = String(filePath).replace(/^\/+/, '');
    return `${API}/${clean}`;
  }

  global.StudentTickets = {
    API,
    fetchJson,
    requireStudent,
    fetchCategories,
    badgeClass,
    formatDate,
    fileUrl,
  };
})(window);
