import { describe, expect, it } from "vitest";
import { RetryableError, backoffMs, withRetry } from "@/lib/retry";

const noSleep = async () => undefined;

describe("withRetry", () => {
  it("retries transient errors and returns the first success", async () => {
    let calls = 0;
    const value = await withRetry(
      async () => {
        calls++;
        if (calls < 3) throw new RetryableError("429");
        return "ok";
      },
      { attempts: 3, sleep: noSleep },
    );
    expect(value).toBe("ok");
    expect(calls).toBe(3);
  });

  it("does not retry a permanent error", async () => {
    let calls = 0;
    await expect(
      withRetry(
        async () => {
          calls++;
          throw new Error("validation_error");
        },
        { attempts: 5, sleep: noSleep },
      ),
    ).rejects.toThrow("validation_error");
    expect(calls).toBe(1);
  });

  it("stops after the last attempt", async () => {
    let calls = 0;
    await expect(
      withRetry(
        async () => {
          calls++;
          throw new RetryableError("503");
        },
        { attempts: 3, sleep: noSleep },
      ),
    ).rejects.toThrow("503");
    expect(calls).toBe(3);
  });

  it("caps the backoff", () => {
    expect(backoffMs(1, 500, 4000, () => 1)).toBe(500);
    expect(backoffMs(4, 500, 4000, () => 1)).toBe(4000);
    expect(backoffMs(10, 500, 4000, () => 1)).toBe(4000);
  });
});
