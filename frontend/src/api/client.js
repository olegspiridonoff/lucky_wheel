/**
 * Клиент API к PHP-бэкенду.
 * В dev-режиме запросы идут через vite-proxy (/api -> http://localhost:8080).
 * Для прода можно задать VITE_API_URL (например https://api.krzmi.ru).
 */
const BASE = import.meta.env.VITE_API_URL || '';

async function request(path, options = {}) {
  const res = await fetch(`${BASE}/api/public.php?${path}`, {
    headers: { 'Content-Type': 'application/json' },
    ...options,
  });
  let data;
  try {
    data = await res.json();
  } catch {
    throw new Error('Сервер вернул некорректный ответ');
  }
  if (!res.ok) {
    const err = new Error(data.error || `HTTP ${res.status}`);
    err.status = res.status;
    err.code = data.code;
    throw err;
  }
  return data;
}

export const api = {
  /** Сегменты колеса (названия/цвета призов) */
  getSegments: () => request('action=segments'),

  /** Статус одноразового токена */
  getStatus: (token) => request(`action=status&token=${encodeURIComponent(token)}`),

  /** Крутка колеса */
  spin: (token) =>
    request('action=spin', { method: 'POST', body: JSON.stringify({ token }) }),
};
