// Retries with exponential backoff and full jitter, for calls that can fail for a moment (an email
// provider at its rate limit, a 5xx, a dropped connection). Only errors the caller marks as
// transient are retried; everything else fails on the first attempt, so a bad request is never
// repeated and a provider outage cannot turn into a retry storm.

export class RetryableError extends Error {}

export type RetryOptions = {
  attempts?: number;
  baseMs?: number;
  maxMs?: number;
  retryable?: (err: unknown) => boolean;
  sleep?: (ms: number) => Promise<void>;
};

export function backoffMs(attempt: number, baseMs: number, maxMs: number, random: () => number = Math.random) {
  return Math.round(random() * Math.min(maxMs, baseMs * 2 ** (attempt - 1)));
}

export async function withRetry<T>(fn: (attempt: number) => Promise<T>, options: RetryOptions = {}): Promise<T> {
  const attempts = Math.max(1, options.attempts ?? 3);
  const baseMs = options.baseMs ?? 500;
  const maxMs = options.maxMs ?? 4000;
  const retryable = options.retryable ?? ((err: unknown) => err instanceof RetryableError);
  const sleep = options.sleep ?? ((ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms)));
  for (let attempt = 1; ; attempt++) {
    try {
      return await fn(attempt);
    } catch (err) {
      if (attempt >= attempts || !retryable(err)) throw err;
      await sleep(backoffMs(attempt, baseMs, maxMs));
    }
  }
}
