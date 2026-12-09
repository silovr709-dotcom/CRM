/* Свой сервер приложения (PHP на своём хостинге, папка server/ в репозитории).
 *
 * Одна фирма: сотрудники входят по логину/паролю, роль проверяет сервер,
 * общая база лежит на своём домене. Если API рядом нет (github.io, dev) —
 * серверный режим просто выключен и приложение работает как раньше. */

import type { RoleId } from '../types';
import { deviceName } from './sync';
import type { Removed, SyncEnvelope } from './sync';
import { emptyRemoved } from './sync';

export interface ServerUser {
  id: string;
  name: string;
  login: string;
  role: RoleId;
  active: boolean;
  createdAt: string;
}

export interface ServerHealth {
  ok: boolean;
  version: number;
  needsSetup: boolean;
  users: number;
  revision: number;
}

export interface ServerUiState {
  /** Проверяли ли, есть ли рядом свой сервер. */
  checked: boolean;
  /** API своего домена отвечает. */
  available: boolean;
  /** Сервер пуст: ещё не создан руководитель. */
  needsSetup: boolean;
  user: ServerUser | null;
  status: 'off' | 'syncing' | 'ok' | 'error';
  error: string;
  lastSyncAt: string;
  revision: number;
}

export interface ServerSession {
  token: string;
  user: ServerUser;
  revision: number;
}

const SESSION_KEY = 'crm-schedule.server.v1';
const REMOVED_KEY = 'crm-schedule.server.removed.v1';

/** Адрес API рядом с приложением: на своём домене это ./api/index.php. */
export function serverApiUrl(action: string, extraQuery = ''): string {
  const base = import.meta.env.BASE_URL || './';
  return `${base}api/index.php?action=${encodeURIComponent(action)}${extraQuery}`;
}

async function call<T>(
  action: string,
  options: { method?: string; body?: unknown; token?: string; timeoutMs?: number; query?: string } = {},
): Promise<T> {
  if (typeof fetch !== 'function') throw new Error('Браузер не умеет сетевые запросы');
  const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
  const timer = controller ? window.setTimeout(() => controller.abort(), options.timeoutMs ?? 12_000) : 0;
  let response: Response;
  try {
    response = await fetch(serverApiUrl(action, options.query), {
      method: options.method ?? 'GET',
      // Своя cookie сессии — третий канал входа, если хостинг режет заголовки.
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        // Токен — двумя заголовками: на части PHP-хостингов (Apache + PHP-FPM)
        // Authorization до PHP не доходит, а X-Auth-Token проходит.
        ...(options.token ? { Authorization: `Bearer ${options.token}`, 'X-Auth-Token': options.token } : {}),
      },
      body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
      signal: controller?.signal,
    });
  } catch {
    // Сеть оборвалась или сервер не ответил вовремя: HTTP-ответа не было вовсе.
    // Помечаем status=0/code='network' — вызывающий код отличает это от отказа
    // сервера (401/403/…) и может повторить запрос.
    const error = new Error('Нет связи с сервером') as Error & { status?: number; code?: string };
    error.status = 0;
    error.code = 'network';
    throw error;
  } finally {
    if (timer) window.clearTimeout(timer);
  }
  let payload: Record<string, unknown> = {};
  try {
    payload = (await response.json()) as Record<string, unknown>;
  } catch {
    throw new Error(`Сервер ответил ${response.status} и это не похоже на API приложения`);
  }
  if (!response.ok || payload.ok === false) {
    const message = typeof payload.message === 'string' ? payload.message : `Сервер ответил ${response.status}`;
    const error = new Error(message) as Error & { status?: number; code?: string };
    error.status = response.status;
    error.code = typeof payload.error === 'string' ? payload.error : '';
    throw error;
  }
  return payload as T;
}

/** Жив ли рядом свой сервер. null — API рядом нет (github.io, dev, чужая папка). */
export async function serverHealth(): Promise<ServerHealth | null> {
  try {
    const raw = await call<Record<string, unknown>>('health', { timeoutMs: 4_000 });
    // Чужие ответы с ok:true (например, перехватчики тестов или другой API)
    // своим сервером не считаем: нужна именно подпись нашего API.
    if (raw.ok !== true || raw.version !== 1 || typeof raw.needsSetup !== 'boolean') return null;
    return {
      ok: true,
      version: Number(raw.version) || 0,
      needsSetup: raw.needsSetup === true,
      users: Number(raw.users) || 0,
      revision: Number(raw.revision) || 0,
    };
  } catch {
    return null;
  }
}

/* ------------------------------- сессия ------------------------------- */

export function loadServerSession(): ServerSession | null {
  try {
    const raw = localStorage.getItem(SESSION_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as Partial<ServerSession>;
    if (!parsed.token || !parsed.user?.id || !parsed.user.login) return null;
    return {
      token: parsed.token,
      user: parsed.user as ServerUser,
      revision: Number(parsed.revision) || 0,
    };
  } catch {
    return null;
  }
}

export function saveServerSession(session: ServerSession | null): void {
  try {
    if (!session) localStorage.removeItem(SESSION_KEY);
    else localStorage.setItem(SESSION_KEY, JSON.stringify(session));
  } catch {
    /* приватный режим: сессия проживёт до закрытия вкладки в памяти вызывающего */
  }
}

/** Удаления для серверной базы: чтобы удалённое не воскресало при слиянии. */
export function loadServerRemoved(): Removed {
  try {
    const raw = localStorage.getItem(REMOVED_KEY);
    if (!raw) return emptyRemoved();
    const parsed = JSON.parse(raw) as Partial<Removed>;
    return {
      clients: parsed.clients ?? {},
      deals: parsed.deals ?? {},
      receipts: parsed.receipts ?? {},
      events: parsed.events ?? {},
      tasks: parsed.tasks ?? {},
    };
  } catch {
    return emptyRemoved();
  }
}

export function saveServerRemoved(removed: Removed): void {
  try {
    localStorage.setItem(REMOVED_KEY, JSON.stringify(removed));
  } catch {
    /* не критично */
  }
}

/* -------------------------------- вход -------------------------------- */

export async function serverSetup(input: { name: string; login: string; password: string }): Promise<ServerSession> {
  const raw = await call<{ token: string; user: ServerUser }>('setup', { method: 'POST', body: input, timeoutMs: 20_000 });
  return { token: raw.token, user: raw.user, revision: 0 };
}

export async function serverLogin(input: { login: string; password: string }): Promise<ServerSession> {
  const raw = await call<{ token: string; user: ServerUser }>('login', { method: 'POST', body: input, timeoutMs: 20_000 });
  return { token: raw.token, user: raw.user, revision: 0 };
}

export async function serverLogout(token: string): Promise<void> {
  try {
    await call('logout', { method: 'POST', token, timeoutMs: 4_000 });
  } catch {
    /* выход локально важнее ответа сервера */
  }
}

export async function serverMe(token: string): Promise<ServerUser> {
  const raw = await call<{ user: ServerUser }>('me', { token, timeoutMs: 20_000 });
  return raw.user;
}

/* ----------------------------- пользователи ----------------------------- */

export async function serverListUsers(token: string): Promise<ServerUser[]> {
  const raw = await call<{ users: ServerUser[] }>('users', { token });
  return raw.users;
}

export async function serverCreateUser(
  token: string,
  input: { name: string; login: string; password: string; role: RoleId },
): Promise<ServerUser> {
  const raw = await call<{ user: ServerUser }>('user_create', { method: 'POST', token, body: input });
  return raw.user;
}

export async function serverUpdateUser(
  token: string,
  input: { id: string; name?: string; role?: RoleId; active?: boolean; password?: string },
): Promise<ServerUser> {
  const raw = await call<{ user: ServerUser }>('user_update', { method: 'POST', token, body: input });
  return raw.user;
}

export async function serverDeleteUser(token: string, id: string): Promise<void> {
  await call('user_delete', { method: 'POST', token, body: { id } });
}

/* -------------------------------- данные -------------------------------- */

export interface ServerPull {
  found: boolean;
  unchanged: boolean;
  revision: number;
  envelope: SyncEnvelope | null;
  updatedAt: string;
  device: string;
}

/** Прочитать общую базу. knownRevision — не тянуть документ, если версия та же. */
export async function serverPull(token: string, knownRevision = 0): Promise<ServerPull> {
  const raw = await call<Record<string, unknown>>('data', {
    token,
    query: knownRevision > 0 ? `&known_revision=${knownRevision}` : '',
  });
  const envelope = (raw.envelope ?? null) as SyncEnvelope | null;
  return {
    found: raw.found === true,
    unchanged: raw.unchanged === true,
    revision: Number(raw.revision) || 0,
    envelope: envelope && typeof envelope === 'object' ? envelope : null,
    updatedAt: typeof raw.updatedAt === 'string' ? raw.updatedAt : '',
    device: typeof raw.device === 'string' ? raw.device : '',
  };
}

export type ServerPush =
  | { ok: true; revision: number }
  | { ok: false; conflict: true; revision: number }
  | { ok: false; conflict: false; error: string };

/** Записать общую базу поверх известной версии. Чужая новая версия — конфликт, не затирание. */
export async function serverPush(token: string, envelope: SyncEnvelope, revision: number): Promise<ServerPush> {
  try {
    const raw = await call<{ revision: number }>('data', {
      method: 'POST',
      token,
      body: { envelope, revision, device: envelope.device },
    });
    return { ok: true, revision: Number(raw.revision) || revision + 1 };
  } catch (error) {
    const shaped = error as Error & { status?: number; code?: string };
    if (shaped.status === 409 || shaped.code === 'conflict') {
      return { ok: false, conflict: true, revision };
    }
    return { ok: false, conflict: false, error: shaped.message || 'Сервер не принял данные' };
  }
}

/* ------------------------- файлы вложений ------------------------- */

/** Описание файла на сервере фирмы: сам файл лежит рядом с базой, не в ней. */
export interface ServerFileMeta {
  name: string;
  mime: string;
  size: number;
  ownerType?: string;
  ownerId?: string;
  by?: string;
  at?: string;
}

/** Какие файлы уже лежат на сервере: id → описание. */
export async function serverListFiles(token: string): Promise<Record<string, ServerFileMeta>> {
  const raw = await call<{ files?: Record<string, ServerFileMeta> }>('files', { token, timeoutMs: 10_000 });
  return raw.files && typeof raw.files === 'object' ? raw.files : {};
}

/** Загрузить файл на сервер фирмы, чтобы он открывался на всех устройствах. */
export async function serverUploadFile(
  token: string,
  id: string,
  blob: Blob,
  meta: { name: string; mime: string; ownerType?: string; ownerId?: string },
): Promise<void> {
  const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
  const timer = controller ? window.setTimeout(() => controller.abort(), 60_000) : 0;
  try {
    const response = await fetch(serverApiUrl('file_upload'), {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        ...(token ? { Authorization: `Bearer ${token}`, 'X-Auth-Token': token } : {}),
        'X-File-Id': id,
        'X-File-Name': encodeURIComponent(meta.name || id),
        'X-File-Mime': meta.mime || blob.type || 'application/octet-stream',
        'X-File-Owner-Type': meta.ownerType ?? '',
        'X-File-Owner': meta.ownerId ?? '',
      },
      body: blob,
      signal: controller?.signal,
    });
    if (!response.ok) throw new Error(`Сервер не принял файл (${response.status})`);
  } finally {
    if (timer) window.clearTimeout(timer);
  }
}

/** Скачать файл с сервера фирмы. Нет файла или нет связи — null, не ошибка. */
export async function serverDownloadFile(token: string, id: string): Promise<Blob | null> {
  const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
  const timer = controller ? window.setTimeout(() => controller.abort(), 30_000) : 0;
  try {
    const response = await fetch(serverApiUrl('file', `&id=${encodeURIComponent(id)}`), {
      method: 'GET',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        ...(token ? { Authorization: `Bearer ${token}`, 'X-Auth-Token': token } : {}),
      },
      signal: controller?.signal,
    });
    if (!response.ok) return null;
    return await response.blob();
  } catch {
    return null;
  } finally {
    if (timer) window.clearTimeout(timer);
  }
}

/** Убрать файл с сервера фирмы (при удалении вложения). */
export async function serverDeleteFile(token: string, id: string): Promise<void> {
  await call('file_delete', { method: 'POST', token, body: { id }, timeoutMs: 10_000 });
}

/* --------------------------- Web Push helpers --------------------------- */

export async function serverPushVapid(): Promise<string | null> {
  try {
    const raw = await call<Record<string, unknown>>('push_vapid', { timeoutMs: 8_000 });
    return typeof raw.publicKey === 'string' ? raw.publicKey : null;
  } catch {
    return null;
  }
}

export async function serverPushSubscribe(
  token: string,
  subscription: PushSubscription,
  team: string,
): Promise<boolean> {
  const json = subscription.toJSON();
  try {
    await call('push_subscribe', {
      method: 'POST',
      token,
      body: {
        endpoint: json.endpoint,
        keys: json.keys,
        team,
        deviceName: deviceName(),
      },
      timeoutMs: 12_000,
    });
    return true;
  } catch {
    return false;
  }
}

export async function serverPushUnsubscribe(token: string, endpoint: string): Promise<boolean> {
  try {
    await call('push_unsubscribe', {
      method: 'POST',
      token,
      body: { endpoint },
      timeoutMs: 12_000,
    });
    return true;
  } catch {
    return false;
  }
}

export interface PushNotifyPayload {
  targets: string[];
  title: string;
  body?: string;
  dealId?: string;
  tag?: string;
  team?: string;
  excludeEndpoint?: string;
}

export async function serverPushNotify(token: string, payload: PushNotifyPayload): Promise<void> {
  try {
    await call('push_notify', {
      method: 'POST',
      token,
      body: payload,
      timeoutMs: 12_000,
    });
  } catch {
    /* push не критичен: данные уже сохранены */
  }
}

/** Сквозная проверка: именно сервер отправляет push на подписанное устройство. */
export async function serverPushTest(token: string, subscription: PushSubscription): Promise<void> {
  const json = subscription.toJSON();
  await call('push_test', {
    method: 'POST',
    token,
    body: { endpoint: json.endpoint },
    timeoutMs: 15_000,
  });
}

export interface ServerScheduledPush {
  id: string;
  notifyAt: string;
  title: string;
  body: string;
  dealId?: string;
}

export async function serverPushSchedule(token: string, items: ServerScheduledPush[]): Promise<void> {
  await call('push_schedule', {
    method: 'POST',
    token,
    body: { items },
    timeoutMs: 15_000,
  });
}

export async function serverPushCronToken(token: string, rotate = false): Promise<string> {
  const raw = await call<Record<string, unknown>>('push_cron_token', {
    method: 'POST',
    token,
    body: { rotate },
    timeoutMs: 12_000,
  });
  if (typeof raw.token !== 'string') throw new Error('Сервер не вернул ключ планировщика');
  return raw.token;
}

export interface PushInboxItem {
  title: string;
  body: string;
  dealId: string;
  tag: string;
  createdAt: string;
}

export async function serverPushInbox(endpoint: string): Promise<PushInboxItem[]> {
  try {
    const raw = await call<Record<string, unknown>>('push_inbox', {
      method: 'GET',
      query: `&endpoint=${encodeURIComponent(endpoint)}`,
      timeoutMs: 12_000,
    });
    return Array.isArray(raw.items) ? (raw.items as PushInboxItem[]) : [];
  } catch {
    return [];
  }
}
