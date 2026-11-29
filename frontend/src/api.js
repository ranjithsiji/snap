/**
 * Thin wrapper over fetch for the JSON API.
 *
 * Same-origin, so the session cookie rides along automatically; the only
 * real work here is turning error payloads into thrown Errors so callers
 * can use try/catch rather than checking status codes everywhere.
 */

class ApiError extends Error {
  constructor(message, status) {
    super(message)
    this.name = 'ApiError'
    this.status = status
  }
}

// What Toolforge's proxy answers when the PHP worker behind it dropped the
// request or was too busy to take it: 502/503/504, with a plain-text body
// like "upstream connect error or disconnect/reset before headers".
const TRANSIENT = new Set([502, 503, 504])

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

async function request(method, path, body) {
  // Only reads are retried: they are safe to repeat, whereas a POST that
  // was dropped after the server acted on it would act twice.
  const attempts = method === 'GET' ? 3 : 1

  for (let attempt = 1; ; attempt++) {
    try {
      return await send(method, path, body)
    } catch (e) {
      const transient = e instanceof TypeError || TRANSIENT.has(e.status)

      if (!transient || attempt >= attempts) {
        throw transient ? friendly(e) : e
      }

      await sleep(400 * attempt)
    }
  }
}

/** The proxy's own wording means nothing to a user; say what happened. */
function friendly(e) {
  return new ApiError(
    'The server did not respond (it may be busy or restarting). Please try again in a moment.',
    e.status ?? 0,
  )
}

async function send(method, path, body) {
  const options = {
    method,
    credentials: 'same-origin',
    headers: { Accept: 'application/json' },
  }

  if (body !== undefined) {
    options.headers['Content-Type'] = 'application/json'
    options.body = JSON.stringify(body)
  }

  const response = await fetch(`/api${path}`, options)

  if (response.status === 204) {
    return null
  }

  const text = await response.text()
  let payload = null

  try {
    payload = text ? JSON.parse(text) : null
  } catch {
    // Non-JSON body (an export, or a server error page).
    if (!response.ok) {
      throw new ApiError(text || response.statusText, response.status)
    }
    return text
  }

  if (!response.ok) {
    throw new ApiError(payload?.error?.message ?? response.statusText, response.status)
  }

  return payload
}

export const api = {
  get: (path) => request('GET', path),
  post: (path, body) => request('POST', path, body ?? {}),
  patch: (path, body) => request('PATCH', path, body ?? {}),
  put: (path, body) => request('PUT', path, body ?? {}),
  delete: (path) => request('DELETE', path),
}

export { ApiError }
