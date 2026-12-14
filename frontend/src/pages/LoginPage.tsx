import { useEffect, useRef, useState, type CSSProperties, type FormEvent, type KeyboardEvent } from 'react'
import { Navigate, useLocation, useNavigate } from 'react-router-dom'
import { AlertCircle, BarChart3, Boxes, Loader2, Lock, LogIn, ShieldCheck, User } from 'lucide-react'
import { useAuth } from '@/auth/AuthContext'
import { apiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { PasswordInput } from '@/components/ui/password-input'
import { Label } from '@/components/ui/label'
import logo from '@/assets/logo.png'
import { APPS_HOME } from '@/lib/navigation'

const HIGHLIGHTS = [
  { icon: Boxes, text: 'Real-time stock' },
  { icon: BarChart3, text: 'Purchasing priority' },
  { icon: ShieldCheck, text: 'Approved flows' },
]

/** a step of the entrance: rises in after `ms` */
const rise = (ms: number) => ({ '--d': `${ms}ms` }) as CSSProperties

/**
 * The cursor's light: a soft glow follows the pointer a little behind it, and the card leans toward it with its
 * shadow falling away from it. Written straight to CSS variables (no re-render); off on touch screens and for
 * anyone who asked the system for less motion.
 */
function useCursorLight() {
  const root = useRef<HTMLDivElement>(null)
  const card = useRef<HTMLDivElement>(null)
  useEffect(() => {
    const el = root.current
    if (!el || typeof window.matchMedia !== 'function') return
    if (!window.matchMedia('(pointer: fine)').matches || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return
    let tx = window.innerWidth / 2, ty = window.innerHeight / 2
    let x = tx, y = ty, frame = 0
    const tick = () => {
      // ease toward the pointer: the glow trails it like a shadow
      x += (tx - x) * 0.12
      y += (ty - y) * 0.12
      el.style.setProperty('--mx', `${x}px`)
      el.style.setProperty('--my', `${y}px`)
      const c = card.current
      if (c) {
        const r = c.getBoundingClientRect()
        const dx = Math.max(-1, Math.min(1, (x - (r.left + r.width / 2)) / (window.innerWidth / 2)))
        const dy = Math.max(-1, Math.min(1, (y - (r.top + r.height / 2)) / (window.innerHeight / 2)))
        c.style.setProperty('--rx', `${(-dy * 5).toFixed(2)}deg`)
        c.style.setProperty('--ry', `${(dx * 6).toFixed(2)}deg`)
        c.style.setProperty('--sx', `${(-dx * 22).toFixed(1)}px`)
        c.style.setProperty('--sy', `${(18 - dy * 18).toFixed(1)}px`)
        c.style.setProperty('--cx', `${x - r.left}px`)
        c.style.setProperty('--cy', `${y - r.top}px`)
      }
      frame = Math.abs(tx - x) + Math.abs(ty - y) > 0.5 ? requestAnimationFrame(tick) : 0
    }
    const move = (e: PointerEvent) => {
      tx = e.clientX
      ty = e.clientY
      el.dataset.lit = '1'
      if (!frame) frame = requestAnimationFrame(tick)
    }
    const leave = () => { delete el.dataset.lit }
    window.addEventListener('pointermove', move, { passive: true })
    document.addEventListener('pointerleave', leave)
    return () => { window.removeEventListener('pointermove', move); document.removeEventListener('pointerleave', leave); cancelAnimationFrame(frame) }
  }, [])
  return { root, card }
}

/** Sign in: one centred card, as in Odoo — the logo above it, the two fields, one button. */
export function LoginPage() {
  const light = useCursorLight()
  const { user, login } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const from = (location.state as { from?: { pathname: string } } | null)?.from?.pathname ?? APPS_HOME

  const [username, setUsername] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const [capsLock, setCapsLock] = useState(false)

  if (user) return <Navigate to={from} replace />

  async function onSubmit(e: FormEvent) {
    e.preventDefault()
    setError(null)
    if (!username.trim() || !password) {
      setError('Fill in your username and password.')
      return
    }
    setSubmitting(true)
    try {
      await login(username.trim(), password)
      navigate(from, { replace: true })
    } catch (err) {
      setError(apiErrorMessage(err, 'Login failed.'))
    } finally {
      setSubmitting(false)
    }
  }

  const watchCaps = (e: KeyboardEvent<HTMLInputElement>) => setCapsLock(e.getModifierState?.('CapsLock') ?? false)

  return (
    <div ref={light.root} className="sw-login relative flex min-h-screen flex-col items-center justify-center overflow-hidden bg-gradient-to-br from-slate-50 via-blue-50 to-indigo-100 px-4 py-10 dark:from-slate-950 dark:via-slate-900 dark:to-indigo-950">
      {/* soft background: drifting glows, a fine dot grid, and the light that follows the cursor */}
      <div aria-hidden className="sw-login-blob pointer-events-none absolute -left-32 -top-32 size-[28rem] rounded-full bg-primary/25 blur-3xl" />
      <div aria-hidden className="sw-login-blob pointer-events-none absolute -bottom-40 -right-24 size-[30rem] rounded-full bg-indigo-400/25 blur-3xl dark:bg-indigo-500/15" />
      <div aria-hidden className="sw-login-blob pointer-events-none absolute left-1/2 top-2/3 size-[22rem] rounded-full bg-sky-300/20 blur-3xl dark:bg-sky-500/10" />
      <div aria-hidden className="pointer-events-none absolute inset-0 opacity-[0.35] [background-image:radial-gradient(hsl(var(--primary)/0.18)_1px,transparent_1px)] [background-size:22px_22px] dark:opacity-20" />
      <div aria-hidden className="sw-login-cursor pointer-events-none absolute inset-0" />

      <main className="relative w-full max-w-[400px]">
        <div className="mb-6 flex flex-col items-center text-center">
          <div className="sw-rise sw-float mb-4 flex size-16 items-center justify-center rounded-2xl bg-white shadow-lg shadow-primary/10 ring-1 ring-black/5 dark:bg-slate-900 dark:ring-white/10">
            <img src={logo} alt="STOCKWISE" className="size-10 object-contain" />
          </div>
          <h1 style={rise(120)} className="sw-rise text-2xl font-semibold tracking-tight text-slate-900 dark:text-white">STOCKWISE</h1>
          <p style={rise(220)} className="sw-rise mt-1 text-sm text-slate-500 dark:text-slate-400">Inventory Intelligence System · PT Surya Inti Gas</p>
        </div>

        <div style={rise(320)} className="sw-rise">
        <div ref={light.card} className="sw-login-card relative overflow-hidden rounded-2xl border border-white/60 bg-white/85 backdrop-blur-sm dark:border-white/10 dark:bg-slate-900/80">
          <div aria-hidden className="sw-login-shine pointer-events-none absolute inset-0" />
          <div className="sw-login-bar h-1 bg-gradient-to-r from-primary via-sky-400 to-primary" />
          <form onSubmit={onSubmit} className="space-y-5 p-7" noValidate>
            <div>
              <h2 className="text-lg font-semibold text-slate-900 dark:text-white">Sign in</h2>
              <p className="text-sm text-muted-foreground">Use the account given by your administrator.</p>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="username">Username / Email</Label>
              <div className="relative">
                <User aria-hidden className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                <Input id="username" className="h-11 pl-9" autoComplete="username" autoFocus placeholder="e.g. fauzan"
                  value={username} onChange={(e) => setUsername(e.target.value)} onKeyUp={watchCaps} required />
              </div>
            </div>

            <div className="space-y-1.5">
              <Label htmlFor="password">Password</Label>
              <div className="relative">
                <Lock aria-hidden className="pointer-events-none absolute left-3 top-1/2 z-10 size-4 -translate-y-1/2 text-muted-foreground" />
                <PasswordInput id="password" className="h-11 pl-9" autoComplete="current-password" placeholder="••••••••"
                  value={password} onChange={(e) => setPassword(e.target.value)} onKeyUp={watchCaps} required />
              </div>
              {capsLock && <p className="text-xs font-medium text-amber-600 dark:text-amber-400">Caps Lock is on.</p>}
            </div>

            {error && (
              <p role="alert" className="flex items-start gap-2 rounded-lg border border-destructive/20 bg-destructive/10 px-3 py-2.5 text-sm text-destructive">
                <AlertCircle className="mt-0.5 size-4 shrink-0" /> {error}
              </p>
            )}

            <Button type="submit" className="h-11 w-full text-sm font-semibold shadow-md shadow-primary/25" disabled={submitting}>
              {submitting ? <><Loader2 className="size-4 animate-spin" /> Signing in…</> : <><LogIn className="size-4" /> Sign in</>}
            </Button>
          </form>
        </div>
        </div>

        <ul style={rise(480)} className="sw-rise mt-6 flex flex-wrap items-center justify-center gap-x-5 gap-y-2 text-xs text-slate-500 dark:text-slate-400">
          {HIGHLIGHTS.map(({ icon: Icon, text }) => (
            <li key={text} className="flex items-center gap-1.5"><Icon className="size-3.5 text-primary" /> {text}</li>
          ))}
        </ul>
      </main>

      <p className="relative mt-10 text-xs text-slate-400 dark:text-slate-500">© {new Date().getFullYear()} PT Surya Inti Gas · STOCKWISE</p>
    </div>
  )
}
