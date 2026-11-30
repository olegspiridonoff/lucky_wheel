/**
 * Клиент API к PHP-бэкенду.
 * В dev-режиме запросы идут через vite-proxy (/api -> http://localhost:8080).
 * Для прода можно задать VITE_API_URL (например https://api.krzmi.ru).
 *
 * РЕЖИМ БЕЗ БЭКЕНДА (для тестирования):
 *   npm run mock                 (VITE_MOCK=1)
 *   или в URL страницы ?mock=1
 * Тогда все запросы обрабатывает локальный мок (src/api/mock.js),
 * состояние — в localStorage.
 */
import {
  mockGetSegments,
  mockGetStatus,
  mockSpin,
} from './mock.js';

const BASE = import.meta.env.VITE_API_URL || '';

export function isMockMode() {
  if (import.meta.env.VITE_MOCK === '1' || import.meta.env.VITE_MOCK === 'true') return true;
  try {
    const q = new URLSearchParams(window.location.search);
    if (q.get('mock') === '1') return true;
    // сохраняем режим при навигации по hash-роутеру
    if (q.has('mock')) localStorage.setItem('krzmi_mock_mode', q.get('mock'));
    return localStorage.getItem('krzmi_mock_mode') === '1';
  } catch {
    return false;
  }
}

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

const MOCK = isMockMode();

export const api = MOCK
  ? {
      getSegments: () => mockGetSegments(),
      getStatus: (token) => mockGetStatus(token),
      spin: (token) => mockSpin(token),
    }
  : {
      /** Сегменты колеса (названия/цвета призов) */
      getSegments: () => request('action=segments'),
      /** Статус одноразового токена */
      getStatus: (token) => request(`action=status&token=${encodeURIComponent(token)}`),
      /** Крутка колеса */
      spin: (token) => request('action=spin', { method: 'POST', body: JSON.stringify({ token }) }),
    };

export const mockMode = MOCK;
