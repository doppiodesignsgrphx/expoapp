// Thin client for the WP Event Manager REST API.
// Contract taken from request logs captured on staging, 2026-11-21 to 2026-11-23.

import { clearCache } from './cache.js';

const BASE = (import.meta.env.VITE_API_BASE || 'https://upgrade.doppiodesignsgrphx.com/wp-json/wpem').replace(/\/$/, '');

const TOKEN_KEY = 'expoapp.token';
const USER_KEY = 'expoapp.user';
const DEVICE_KEY = 'expoapp.device';

// The token is kept for this browser tab only (sessionStorage), on purpose.
// The plugin's token embeds the account password, so it must not be stored long term.
export const session = {
  get token() {
    return sessionStorage.getItem(TOKEN_KEY) || '';
  },
  get user() {
    try {
      return JSON.parse(sessionStorage.getItem(USER_KEY) || 'null');
    } catch {
      return null;
    }
  },
  save(token, user) {
    sessionStorage.setItem(TOKEN_KEY, token);
    sessionStorage.setItem(USER_KEY, JSON.stringify(user || {}));
  },
  clear() {
    sessionStorage.removeItem(TOKEN_KEY);
    sessionStorage.removeItem(USER_KEY);
    clearCache();
  },
};

export function deviceId() {
  let id = localStorage.getItem(DEVICE_KEY);
  if (!id) {
    id = (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2)).toUpperCase();
    localStorage.setItem(DEVICE_KEY, id);
  }
  return id;
}

export class ApiError extends Error {
  constructor(message, code) {
    super(message);
    this.code = code;
  }
}

// The API reports failures inside the body ("code": 418) while still answering HTTP 200,
// so the body code is what decides success.
async function request(path, { method = 'GET', query, json, form, auth = true, base = BASE } = {}) {
  const url = new URL(base + path);
  Object.entries(query || {}).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') url.searchParams.set(k, v);
  });

  const headers = { Accept: 'application/json' };
  if (auth && session.token) headers.Authorization = `Bearer ${session.token}`;

  let body;
  if (json) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(json);
  } else if (form) {
    body = new FormData();
    Object.entries(form).forEach(([k, v]) => body.append(k, v));
  }

  let res;
  try {
    res = await fetch(url, { method, headers, body });
  } catch {
    throw new ApiError('Could not reach the server. Check the connection and try again.', 0);
  }

  let data = null;
  try {
    data = await res.json();
  } catch {
    throw new ApiError(`The server sent an unreadable reply (HTTP ${res.status}).`, res.status);
  }

  const code = Number(data?.code ?? res.status);
  if (!res.ok || code >= 400) {
    if (code === 401 || res.status === 401) session.clear();
    throw new ApiError(data?.message || `Request failed (${code}).`, code);
  }
  return data?.data ?? data;
}

export async function login(username, password) {
  const data = await request('/applogin', { method: 'POST', json: { username, password }, auth: false });
  if (!data?.token) throw new ApiError('Sign-in did not return a token.', 0);
  // Keep the name typed at sign-in so the profile can show who is signed in
  // even if the site sends no name fields back.
  const user = { ...(data.user || {}), login: username };
  session.save(data.token, user);
  return user;
}

// Attendee sign-in by one-time code. The site does not have these routes yet.
// Set VITE_OTP_BASE once they exist (expects POST /request and POST /verify).
const OTP_BASE = (import.meta.env.VITE_OTP_BASE || '').replace(/\/$/, '');

async function otpCall(path, body) {
  if (!OTP_BASE) throw new ApiError('Attendee sign-in is not switched on yet.', 0);
  const res = await fetch(OTP_BASE + path, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || data.ok === false) throw new ApiError(data.message || 'That did not work. Try again.', res.status);
  return data;
}
export const requestCode = (contact) => otpCall('/request', { contact });
export const verifyCode = (contact, code) => otpCall('/verify', { contact, code });

// How many records to ask for per request. The site caps this (100 by default).
// If the cap is raised on the site, set VITE_PAGE_SIZE to match; the app falls
// back to 100 on its own if the site refuses the larger size.
const PAGE_SIZE = Math.max(1, Number(import.meta.env.VITE_PAGE_SIZE) || 100);

// Loads every page of a list. The first page tells us how many pages there are;
// the rest are fetched at the same time, a few at once.
async function fetchAll(path, query, listKey) {
  let size = PAGE_SIZE;
  let first;
  try {
    first = await request(path, { query: { ...query, per_page: size, page: 1 } });
  } catch (err) {
    if (size <= 100 || err.code === 401 || err.code === 0) throw err;
    size = 100;
    first = await request(path, { query: { ...query, per_page: size, page: 1 } });
  }
  const items = [...(first[listKey] || [])];
  const pages = Math.min(Number(first.total_pages || 1), 200);
  const rest = [];
  for (let page = 2; page <= pages; page += 1) rest.push(page);
  const results = new Array(rest.length);
  let next = 0;
  async function worker() {
    while (next < rest.length) {
      const i = next;
      next += 1;
      const data = await request(path, { query: { ...query, per_page: size, page: rest[i] } });
      results[i] = data[listKey] || [];
    }
  }
  await Promise.all(Array.from({ length: Math.min(6, rest.length) }, worker));
  results.forEach((list) => items.push(...list));
  return items;
}

export function listEvents({ search, withRegistrations } = {}) {
  return fetchAll(
    '/events',
    { search, registrations: withRegistrations ? true : undefined, status: search || withRegistrations ? undefined : 'publish' },
    'events'
  );
}

// Ticket options for an event, with price and stock.
export function listTickets(eventId) {
  return fetchAll(`/events/${eventId}/tickets`, {}, 'event_tickets');
}

// Point of sale and transfers. These routes come from the oems-expo-pos site
// snippet, not from the event plugin.
const POS_BASE = (import.meta.env.VITE_POS_BASE || BASE.replace(/\/wpem$/, '/oems-expo/v1')).replace(/\/$/, '');

async function pos(path, options) {
  try {
    return await request(path, { ...options, base: POS_BASE });
  } catch (err) {
    if (/no route/i.test(err.message || '')) throw new ApiError('Ticket sales, orders and transfers are not switched on for this site yet, or the site snippet is out of date.', 404);
    throw err;
  }
}

export const createPosOrder = (body) => pos('/pos/orders', { method: 'POST', json: body });
export const markOrderPaid = (orderId, method) => pos(`/pos/orders/${orderId}/paid`, { method: 'POST', json: { method } });
export const textOrderAgain = (orderId) => pos(`/pos/orders/${orderId}/text`, { method: 'POST', json: {} });
export const transferTicket = (body) => pos('/transfers', { method: 'POST', json: body });
// The registration form fields a transfer asks the new holder for, beyond name, email and phone.
export const transferFields = () => pos('/transfers/fields').then((data) => data?.fields || []);

// Orders for an event. The site sends them a page at a time; every page is read
// once so the list can be searched and filtered without another trip.
export async function listOrders(eventId) {
  const all = [];
  for (let page = 1; page <= 100; page += 1) {
    const data = await pos('/orders', { query: { event_id: eventId, page, per_page: 100 } });
    all.push(...(data?.orders || []));
    if (page >= Number(data?.total_pages || 1)) break;
  }
  return all;
}
export const readOrder = (orderId) => pos(`/orders/${orderId}`);
export const addOrderNote = (orderId, note) => pos(`/orders/${orderId}/note`, { method: 'POST', json: { note } });
export const cancelOrder = (orderId, reason) => pos(`/orders/${orderId}/cancel`, { method: 'POST', json: { reason } });

// What staff call the state of an order.
export function orderState(order) {
  const status = String(order?.status || '');
  if (status === 'refunded') return { id: 'closed', label: 'Refunded', tone: '' };
  if (status === 'cancelled' || status === 'failed') return { id: 'closed', label: status === 'failed' ? 'Payment failed' : 'Cancelled', tone: 'bad' };
  if (order?.paid || status === 'completed') return { id: 'paid', label: 'Paid', tone: 'good' };
  if (['cod', 'cheque'].includes(order?.payment_method)) return { id: 'due', label: 'Outstanding balance', tone: 'due' };
  return { id: 'waiting', label: 'Pending', tone: '' };
}
// The customer's own form, opened from the texted link. The order key in the link is the pass.
export const readRegisterForm = (orderId, key) => pos(`/register/${orderId}`, { query: { key }, auth: false });
export const saveRegisterForm = (orderId, key, attendees) => pos(`/register/${orderId}`, { method: 'POST', query: { key }, json: { attendees }, auth: false });

export function listAttendees(eventId) {
  return fetchAll(`/events/${eventId}/attendees`, {}, 'event_attendees');
}

// The WooCommerce order behind a registration: status, payment method and total.
export function getOrder(eventId, orderId) {
  return request(`/events/${eventId}/orders/${orderId}`);
}

// An order still owes money when it has not been paid yet. Pay at registration
// (cod) and check orders count as unpaid until staff mark the order completed.
const PAY_LATER = ['cod', 'cheque'];
export const balanceDue = (order) => Boolean(order) && (
  ['pending', 'on-hold', 'failed'].includes(order.status)
  || (PAY_LATER.includes(order.payment_method) && order.status !== 'completed')
);

// Session types are a site taxonomy. The event list does not say which type an
// event has, but it can be filtered by type. So the types are read first, then
// the events of each type, and every event is tagged with the names it came back under.
export async function listEventTypes() {
  const data = await request('/taxonomy-list', { query: { taxonomy: 'event_listing_type' } });
  return data?.terms || [];
}

export async function listSessions() {
  const events = await listEvents();
  const tags = new Map();
  try {
    const types = await listEventTypes();
    let next = 0;
    const worker = async () => {
      while (next < types.length) {
        const type = types[next];
        next += 1;
        const ofType = await fetchAll('/events', { type: type.id, status: 'publish' }, 'events');
        ofType.forEach((ev) => tags.set(ev.id, [...(tags.get(ev.id) || []), type.name]));
      }
    };
    await Promise.all(Array.from({ length: Math.min(6, types.length) }, worker));
  } catch {
    // Types could not be read. The sessions still list, without tags.
  }
  return events.map((ev) => (tags.has(ev.id) ? { ...ev, event_types: tags.get(ev.id) } : ev));
}

// The type names on an event, however they arrived.
export function eventTypes(ev) {
  const raw = ev?.event_types ?? ev?.event_type ?? ev?.types ?? ev?.meta_data?._event_type ?? [];
  return (Array.isArray(raw) ? raw : [raw]).map((t) => (t && typeof t === 'object' ? t.name : t)).filter(Boolean).map(String);
}

export function getAttendee(eventId, attendeeId) {
  return request(`/events/${eventId}/attendees/${attendeeId}`);
}

// checkedIn = true checks the attendee in, false undoes it.
export function setCheckin(eventId, attendeeId, checkedIn) {
  return request(`/events/${eventId}/attendees/${attendeeId}/checkin`, {
    method: 'POST',
    query: { force: checkedIn ? 'true' : 'false', checkin_source: 'app', checkin_device_id: deviceId() },
  });
}

// Check in from a stock ticket QR code ("event-order-attendee").
export function checkinByTicketCode(eventId, attendeeId, code) {
  return request(`/events/${eventId}/attendees/${attendeeId}/qrcode/${encodeURIComponent(code)}`, {
    method: 'POST',
    form: { code, checkin_source: 'app', checkin_device_id: deviceId(), checkin_device_name: 'expoapp' },
  });
}

// Helpers for reading an attendee record.
export const meta = (attendee, key) => attendee?.meta_data?.[key] ?? '';
export const fullName = (a) => [meta(a, '_attendee_name') || a?.name, meta(a, '_attendee_last_name')].filter(Boolean).join(' ');
export const isCheckedIn = (a) => String(meta(a, '_check_in')) === '1';
export const uniqueId = (a) => String(meta(a, '_attendee_unique_id') || '').toUpperCase();
// True when the registration carries a ticket. A purchase always creates an order,
// so a registration with no order number (the middle number of the ticket code) has no ticket.
const filled = (v) => {
  const t = Array.isArray(v) ? v.join('') : String(v ?? '').trim();
  return t !== '' && t !== 'None' && t !== '[]' && t !== '0';
};
export const hasTicket = (a) => filled(meta(a, '_order_id'));
export const ticketCode = (eventId, a) => `${eventId}-${meta(a, '_order_id')}-${a.id}`;

// What gets encoded on the badge: the random badge code when the site has issued one,
// otherwise the stock ticket code.
export const badgeCode = (eventId, a) => uniqueId(a) || ticketCode(eventId, a);

// A copy of an attendee with its check-in state changed, for updating the
// screen at once without waiting to re-read the record.
export function withCheckin(attendee, checkedIn) {
  const now = new Date();
  const pad = (n) => String(n).padStart(2, '0');
  const stamp = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}`;
  return {
    ...attendee,
    meta_data: {
      ...attendee.meta_data,
      _check_in: checkedIn ? '1' : '0',
      _checkin_time: checkedIn ? stamp : attendee.meta_data?._checkin_time,
    },
  };
}
