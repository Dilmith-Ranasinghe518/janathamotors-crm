import { useEffect, useState } from 'react'
import { MessageCircle, Share2 } from 'lucide-react'
import { api, apiErrorMessage } from '../lib/api'
import { Button, Input, Modal, Select } from './ui'

const WA_GREEN = '#1fa855'

/** 0771234567 / +94 77 123 4567 -> 94771234567 (the form WhatsApp links use), or '' if it isn't a phone number. */
export function whatsappNumber(phone) {
  let digits = String(phone ?? '').replace(/\D+/g, '')
  if (digits.startsWith('00')) digits = digits.slice(2)
  if (digits.length === 10 && digits[0] === '0') digits = `94${digits.slice(1)}`
  else if (digits.length === 9 && digits[0] !== '0') digits = `94${digits}`
  return digits.length >= 10 && digits.length <= 15 ? digits : ''
}

/** Phones and tablets that can hand a PDF file to WhatsApp through the share menu. */
function canSharePdf() {
  try {
    return (
      window.matchMedia('(pointer: coarse)').matches &&
      Boolean(navigator.canShare?.({ files: [new File(['%PDF'], 'bill.pdf', { type: 'application/pdf' })] }))
    )
  } catch {
    return false
  }
}

/** "WhatsApp" button for an invoice. compact = the small style used in the invoice list. */
export function WhatsAppSendButton({ invoice, compact = false }) {
  const [open, setOpen] = useState(false)
  if (invoice.status === 'cancelled') return null

  return (
    <>
      {compact ? (
        <button
          type="button"
          onClick={() => setOpen(true)}
          className="flex items-center gap-1 rounded-lg border border-[var(--line)] bg-[var(--surface)] px-2.5 py-1 text-xs font-bold hover:bg-[var(--accent-soft)] transition shadow-2xs"
          style={{ color: WA_GREEN }}
          title="Send the bill on WhatsApp"
        >
          <MessageCircle className="h-3.5 w-3.5" />
          <span>WhatsApp</span>
        </button>
      ) : (
        <Button variant="secondary" onClick={() => setOpen(true)}>
          <MessageCircle className="h-4 w-4" style={{ color: WA_GREEN }} /> WhatsApp
        </Button>
      )}
      {open && <WhatsAppSendModal invoice={invoice} onClose={() => setOpen(false)} />}
    </>
  )
}

export function WhatsAppSendModal({ invoice, onClose }) {
  const hasTin = Boolean(invoice.customer_tin || invoice.customer?.tin)
  const [shareable] = useState(canSharePdf)
  const [type, setType] = useState('normal')
  const [prepared, setPrepared] = useState(null)
  const [phone, setPhone] = useState('')
  const [message, setMessage] = useState('')
  const [file, setFile] = useState(null)
  const [error, setError] = useState('')
  const [done, setDone] = useState('')

  useEffect(() => {
    let live = true
    setPrepared(null)
    setFile(null)
    setError('')
    api
      .post(`/invoices/${invoice.id}/whatsapp`, { type })
      .then(({ data }) => {
        if (!live) return
        setPrepared(data)
        setPhone((current) => current || data.phone_display || '')
        setMessage(data.message)
      })
      .catch((err) => live && setError(apiErrorMessage(err, 'Could not prepare the message.')))
    if (shareable) {
      api
        .get(`/invoices/${invoice.id}/pdf`, { params: { type: type === 'vat' ? 'vat' : undefined }, responseType: 'blob' })
        .then((r) => live && setFile(r.data))
        .catch(() => live && setError('Could not prepare the PDF. You can still send the link.'))
    }
    return () => {
      live = false
    }
  }, [invoice.id, type, shareable])

  const number = whatsappNumber(phone)
  const badNumber = phone.trim() !== '' && !number
  const chatUrl = `https://wa.me/${number}?text=${encodeURIComponent(message)}`

  async function sharePdf() {
    // With the file attached the link is not needed, so it is left out of the caption.
    const caption = message
      .replace(prepared.url, '')
      .replace(/\(This link works[^)]*\)/, '')
      .replace(/\n{3,}/g, '\n\n')
      .trim()
    try {
      await navigator.share({ files: [new File([file], prepared.file_name, { type: 'application/pdf' })], text: caption })
      setDone('Shared. Check WhatsApp to make sure it was sent.')
    } catch (err) {
      if (err?.name !== 'AbortError') setError('This phone could not share the file. Use "Open chat with link" instead.')
    }
  }

  return (
    <Modal title={`Send ${invoice.invoice_no} on WhatsApp`} onClose={onClose}>
      <div className="space-y-4">
        {hasTin && (
          <Select label="Bill" value={type} onChange={(e) => setType(e.target.value)}>
            <option value="normal">Normal bill</option>
            <option value="vat">Tax invoice (VAT bill)</option>
          </Select>
        )}
        <div>
          <Input
            label="Customer's WhatsApp number"
            value={phone}
            onChange={(e) => setPhone(e.target.value)}
            placeholder="e.g. 077 123 4567"
            inputMode="tel"
          />
          <p className={`mt-1 text-xs ${badNumber ? 'text-[var(--critical)]' : 'text-[var(--muted)]'}`}>
            {badNumber
              ? 'This doesn\u2019t look like a phone number. Check it, or leave it empty to pick the contact in WhatsApp.'
              : number
                ? `Opens the chat with +${number}.`
                : 'No number: WhatsApp will ask you to choose the contact.'}
          </p>
        </div>
        <label className="flex flex-col gap-1 text-sm">
          <span className="font-medium text-[var(--ink)]">Message</span>
          <textarea
            rows={8}
            value={message}
            onChange={(e) => setMessage(e.target.value)}
            disabled={!prepared}
            className="w-full rounded-lg border border-[var(--line)] bg-[var(--paper)] px-3 py-2 text-sm text-[var(--ink)] outline-none focus:border-[var(--accent)] disabled:opacity-60"
            placeholder={prepared ? '' : 'Preparing…'}
          />
        </label>

        {error && <p className="text-sm text-[var(--critical)]">{error}</p>}
        {done && <p className="text-sm font-medium" style={{ color: WA_GREEN }}>{done}</p>}

        <div className="flex flex-col gap-2">
          {shareable && (
            <Button onClick={sharePdf} disabled={!prepared || !file} className="w-full py-3 text-base" style={{ background: WA_GREEN }}>
              <Share2 className="h-4 w-4" /> {file ? 'Share PDF on WhatsApp' : 'Preparing PDF…'}
            </Button>
          )}
          <a
            href={prepared && !badNumber ? chatUrl : undefined}
            target="_blank"
            rel="noopener noreferrer"
            aria-disabled={!prepared || badNumber}
            onClick={(e) => {
              if (!prepared || badNumber) e.preventDefault()
              else setDone('WhatsApp opened. Press Send there to deliver the bill.')
            }}
            className={`inline-flex w-full items-center justify-center gap-2 rounded-lg px-4 py-3 text-base font-semibold transition ${
              shareable ? 'border border-[var(--line)] text-[var(--ink)] hover:bg-[var(--paper)]' : 'text-white hover:opacity-90'
            } ${!prepared || badNumber ? 'pointer-events-none opacity-50' : ''}`}
            style={shareable ? undefined : { background: WA_GREEN }}
          >
            <MessageCircle className="h-4 w-4" /> {shareable ? 'Open chat with link' : 'Open WhatsApp'}
          </a>
        </div>
        <p className="text-xs text-[var(--muted)]">
          {shareable
            ? 'Share PDF sends the bill file itself. Choose WhatsApp, then the customer.'
            : 'Opens WhatsApp (app or web) with the message ready. The customer taps the link to open the PDF.'}{' '}
          Bill links work for {prepared?.link_days ?? 30} {prepared?.link_days === 1 ? 'day' : 'days'} and don&rsquo;t need a login.
        </p>
      </div>
    </Modal>
  )
}
