import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";

test("tenant switcher has no visible label and keeps an aria-label", async () => {
  const source = await readFile(
    new URL("../src/components/ui/tenant-switcher.tsx", import.meta.url),
    "utf8",
  );

  assert.doesNotMatch(source, /<Label>/);
  assert.match(source, /aria-label=\{label\}/);
});
