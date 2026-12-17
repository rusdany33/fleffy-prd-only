import { createContext, useCallback, useContext, useEffect, useRef, useState, type ReactNode } from 'react'
import type { AppData } from './types'
import { RuleError } from './logic'
import { seedData } from './seed'
import { API_URL, fetchData, pushData, saveRole } from './api'

const KEY = 'fleffy-prd-only:v1'

function load(): AppData {
  try {
    const raw = localStorage.getItem(KEY)
    if (raw) {
      const d = JSON.parse(raw) as AppData
      if (d && d.version === 1 && Array.isArray(d.orders)) return d
    }
  } catch { /* storage tidak tersedia → pakai data contoh */ }
  return seedData()
}

interface Toast { id: number; kind: 'ok' | 'err'; text: string }

interface Store {
  data: AppData
  /** Jalankan aksi; kembalikan true jika berhasil. Error aturan ditampilkan sebagai toast. */
  run: (fn: (d: AppData) => AppData, okText?: string) => boolean
  setData: (d: AppData) => void
  /** Ganti semua data dengan data contoh. */
  reset: () => void
  toasts: Toast[]
  toast: (kind: Toast['kind'], text: string) => void
  storageOk: boolean
}

const Ctx = createContext<Store | null>(null)

export function StoreProvider({ children }: { children: ReactNode }) {
  return API_URL ? <ApiStore>{children}</ApiStore> : <LocalStore>{children}</LocalStore>
}

const withRole = (d: AppData, from: AppData): AppData => ({ ...d, settings: { ...d.settings, role: from.settings.role } })
const RESET_OK = 'Data contoh dimuat ulang.'

/** Data di localStorage (GitHub Pages). */
function LocalStore({ children }: { children: ReactNode }) {
  const [data, setData] = useState<AppData>(load)
  const [storageOk, setStorageOk] = useState(true)
  const { toasts, toast } = useToasts()

  useEffect(() => {
    try { localStorage.setItem(KEY, JSON.stringify(data)) } catch { setStorageOk(false) }
  }, [data])

  const change = (next: AppData, okText?: string) => {
    setData(next)
    if (okText) toast('ok', okText)
  }
  return <Provider value={{ data, setData: change, reset: () => change(withRole(seedData(), data), RESET_OK), toasts, toast, storageOk }}>{children}</Provider>
}

/** Data di MySQL lewat API PHP. Pesan berhasil baru muncul setelah server menyimpan. */
function ApiStore({ children }: { children: ReactNode }) {
  const [data, setData] = useState<AppData | null>(null)
  const [error, setError] = useState('')
  const revision = useRef(0)
  const busy = useRef(false)
  const { toasts, toast } = useToasts()

  const refresh = useCallback(async () => {
    let r = await fetchData()
    if (!r.data) {
      await pushData(seedData(), r.revision, true)
      r = await fetchData()
    }
    revision.current = r.revision
    setData(r.data)
  }, [])

  // Penanda `busy` mencegah pemuatan ganda (StrictMode) mengisi data contoh dua kali.
  useEffect(() => {
    if (busy.current) return
    busy.current = true
    refresh().catch((e: Error) => setError(e.message)).finally(() => { busy.current = false })
  }, [refresh])

  if (!data) return <main className="content">{error ? <div className="banner err">{error}</div> : <p>Memuat data…</p>}</main>

  const save = async (next: AppData, okText?: string, isReset = false) => {
    if (busy.current) return toast('err', 'Penyimpanan sebelumnya belum selesai. Coba lagi.')
    busy.current = true
    setData(next)
    try {
      revision.current = await pushData(next, revision.current, isReset)
      if (okText) toast('ok', okText)
    } catch (e) {
      toast('err', (e as Error).message)
      await refresh().catch(() => setData(data))
    } finally { busy.current = false }
  }
  const change = (next: AppData, okText?: string) => {
    if (next.settings.role === data.settings.role) return void save(next, okText)
    // Mengganti peran hanya berlaku di perangkat ini, jadi tidak dikirim ke server.
    saveRole(next.settings.role)
    setData(next)
  }
  return (
    <Provider value={{ data, setData: change, reset: () => void save(withRole(seedData(), data), RESET_OK, true), toasts, toast, storageOk: true }}>
      {children}
    </Provider>
  )
}

function useToasts() {
  const [toasts, setToasts] = useState<Toast[]>([])
  const toast = useCallback((kind: Toast['kind'], text: string) => {
    const id = Date.now() + Math.random()
    setToasts((t) => [...t, { id, kind, text }])
    setTimeout(() => setToasts((t) => t.filter((x) => x.id !== id)), 3800)
  }, [])

  return { toasts, toast }
}

type Base = Omit<Store, 'run' | 'setData'> & { setData: (d: AppData, okText?: string) => void }

/** `run` menjalankan aturan bisnis di browser; hasilnya disimpan oleh LocalStore atau ApiStore. */
function Provider({ value, children }: { value: Base; children: ReactNode }) {
  const { data, setData, toast } = value

  const run = useCallback((fn: (d: AppData) => AppData, okText?: string) => {
    try {
      const next = fn(data)
      setData(next, okText)
      return true
    } catch (e) {
      toast('err', e instanceof RuleError || e instanceof Error ? e.message : 'Terjadi kesalahan. Coba lagi.')
      return false
    }
  }, [data, setData, toast])

  return <Ctx.Provider value={{ ...value, run }}>{children}</Ctx.Provider>
}

export function useStore() {
  const s = useContext(Ctx)
  if (!s) throw new Error('StoreProvider missing')
  return s
}
