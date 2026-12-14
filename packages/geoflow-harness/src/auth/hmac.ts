import { createHash, createHmac, timingSafeEqual } from 'node:crypto'

export const HEADER_TIMESTAMP = 'x-geoflow-harness-timestamp'
export const HEADER_SIGNATURE = 'x-geoflow-harness-signature'
const MAX_SKEW_SECONDS = 300

export function canonicalString(timestamp: string, method: string, path: string, rawBody: string): string {
  const normalizedMethod = method.toUpperCase()
  const normalizedPath = '/' + path.replace(/^\/+/, '')
  const bodyHash = createHash('sha256').update(rawBody, 'utf8').digest('hex')
  return `${normalizedMethod}\n${normalizedPath}\n${timestamp}\n${bodyHash}`
}

export function signRequest(
  secret: string,
  method: string,
  path: string,
  rawBody: string,
  timestamp?: number,
): { 'X-GEOFlow-Harness-Timestamp': string; 'X-GEOFlow-Harness-Signature': string } {
  const ts = String(timestamp ?? Math.floor(Date.now() / 1000))
  const sig = createHmac('sha256', secret)
    .update(canonicalString(ts, method, path, rawBody), 'utf8')
    .digest('hex')
  return {
    'X-GEOFlow-Harness-Timestamp': ts,
    'X-GEOFlow-Harness-Signature': sig,
  }
}

export function verifyRequest(
  secret: string,
  method: string,
  path: string,
  rawBody: string,
  timestamp: string | undefined,
  signature: string | undefined,
  now?: number,
): boolean {
  if (!secret || !timestamp || !signature || !/^\d+$/.test(timestamp)) {
    return false
  }
  const tsInt = Number.parseInt(timestamp, 10)
  const current = now ?? Math.floor(Date.now() / 1000)
  if (Math.abs(current - tsInt) > MAX_SKEW_SECONDS) {
    return false
  }
  const expected = createHmac('sha256', secret)
    .update(canonicalString(timestamp, method, path, rawBody), 'utf8')
    .digest('hex')
  const a = Buffer.from(expected, 'utf8')
  const b = Buffer.from(signature, 'utf8')
  if (a.length !== b.length) {
    return false
  }
  return timingSafeEqual(a, b)
}
