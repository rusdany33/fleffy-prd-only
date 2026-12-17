import type { AppData, Role, Settings } from './types'

/**
 * Alamat API PHP. Kosong = data disimpan di localStorage (dipakai di GitHub Pages,
 * yang tidak dapat menjalankan PHP). Diisi lewat mode `api`, lihat `.env.api`.
 */
export const API_URL: string = import.meta.env.VITE_API_URL ?? ''

/** Peran dipilih per perangkat, jadi tidak ikut disimpan di database. */
const ROLE_KEY = 'fleffy-prd-only:role'
export const saveRole = (r: Role) => localStorage.setItem(ROLE_KEY, r)
const loadRole = (): Role => {
  const r = localStorage.getItem(ROLE_KEY)
  return r === 'owner' || r === 'finance' ? r : 'admin'
}

type ServerData = Omit<AppData, 'settings'> & { settings: Omit<Settings, 'role'> }

async function call<T>(init?: RequestInit): Promise<T> {
  let res: Response
  try { res = await fetch(`${API_URL}/data`, init) } catch { throw new Error('Server tidak dapat dihubungi. Data belum tersimpan.') }
  const body = await res.json().catch(() => null)
  if (!res.ok || !body) throw new Error(body?.error ?? 'Server tidak dapat dihubungi. Data belum tersimpan.')
  return body as T
}

export async function fetchData(): Promise<{ revision: number; data: AppData | null }> {
  const r = await call<{ revision: number; data: ServerData | null }>()
  return { revision: r.revision, data: r.data && { ...r.data, settings: { ...r.data.settings, role: loadRole() } } }
}

export async function pushData(data: AppData, revision: number, reset = false): Promise<number> {
  const body = JSON.stringify({ revision, data, reset })
  return (await call<{ revision: number }>({ method: 'PUT', headers: { 'Content-Type': 'application/json' }, body })).revision
}
