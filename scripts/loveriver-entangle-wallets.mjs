#!/usr/bin/env node
/**
 * Mock wallet addresses for the Loveriver Entangle load tests.
 *
 * The chain's miner set is addressed by 20-byte accounts, and a load test wants
 * thousands of distinct ones. Generating real keys for that is the wrong thing
 * to commit: a fixture full of private keys is a wallet, even if every address is
 * empty today. These addresses are therefore deterministic and unspendable -
 * there is no key behind any of them, so nothing in the fixture can sign, hold
 * funds or be swept by accident.
 *
 * The address bytes are the first 20 bytes of sha256("<seed>:<index>"), rendered
 * with the EIP-55 checksum so the strings are valid mixed-case addresses rather
 * than lookalikes. That makes the file reproducible on any machine: the same
 * seed and count always produce the same bytes, which is what `--check` compares.
 *
 * It lives under scripts/fixtures rather than examples/ on purpose. package.json
 * publishes `examples` in its `files` list, so half a megabyte of chain test data
 * stored there would be packed into every `npm pack`/publish of the CLI.
 *
 *     npm run wallets:mock                       # rewrite the fixture
 *     npm run wallets:mock -- --check            # verify it is up to date
 *     node scripts/loveriver-entangle-wallets.mjs --count 100 --out /tmp/w.json
 *
 * Exit codes: 0 written (or, with --check, already up to date), 1 the fixture
 * drifted from the generator, 2 usage error.
 */
import { createHash } from "node:crypto";
import { readFile, writeFile } from "node:fs/promises";
import { fileURLToPath } from "node:url";

import { getAddress } from "viem";

const DEFAULT_COUNT = 9999;
const DEFAULT_SEED = "loveriver-entangle";
const DEFAULT_OUT = fileURLToPath(
  new URL("./fixtures/loveriver-entangle-wallets.json", import.meta.url),
);

const NOTE =
  "Deterministic mock addresses for Loveriver Entangle load tests. No private " +
  "key exists for any of them, so nothing here can sign or hold funds. " +
  "Regenerate with `npm run wallets:mock`; `--check` fails when this drifts.";

/** The address for one index: 20 bytes of sha256, checksummed per EIP-55. */
function addressAt(seed, index) {
  const digest = createHash("sha256").update(`${seed}:${index}`).digest("hex");
  return getAddress(`0x${digest.slice(0, 40)}`);
}

/** The fixture, exactly as it is committed (the array order is part of it). */
function build({ seed, count }) {
  const addresses = [];
  const seen = new Set();
  for (let index = 0; addresses.length < count; index += 1) {
    const address = addressAt(seed, index);
    // A duplicate would mean a sha256 collision; skipping still guarantees that
    // `count` distinct addresses are generated rather than 9,998 and a repeat.
    if (seen.has(address)) continue;
    seen.add(address);
    addresses.push(address);
  }
  return { version: 1, kind: "mock-wallet-addresses", note: NOTE, seed, count, addresses };
}

function usage(message) {
  console.error(`error: ${message}`);
  console.error(
    "usage: node scripts/loveriver-entangle-wallets.mjs [--count <n>] [--seed <text>] " +
      "[--out <path>] [--check]",
  );
  process.exit(2);
}

function parse(argv) {
  const options = { count: DEFAULT_COUNT, seed: DEFAULT_SEED, out: DEFAULT_OUT, check: false };
  for (let index = 0; index < argv.length; index += 1) {
    const flag = argv[index];
    const value = () => {
      const next = argv[index + 1];
      if (next === undefined) usage(`${flag} needs a value`);
      index += 1;
      return next;
    };
    if (flag === "--count") {
      const raw = value();
      if (!/^[1-9][0-9]*$/.test(raw)) usage(`--count must be a positive integer, got ${raw}`);
      options.count = Number(raw);
    } else if (flag === "--seed") {
      options.seed = value();
      if (options.seed.length === 0) usage("--seed must not be empty");
    } else if (flag === "--out") {
      options.out = value();
    } else if (flag === "--check") {
      options.check = true;
    } else if (flag === "--help" || flag === "-h") {
      console.log(
        "usage: node scripts/loveriver-entangle-wallets.mjs [--count <n>] [--seed <text>] " +
          "[--out <path>] [--check]",
      );
      process.exit(0);
    } else {
      usage(`unknown option ${flag}`);
    }
  }
  return options;
}

const options = parse(process.argv.slice(2));
const text = `${JSON.stringify(build(options), null, 2)}\n`;

if (options.check) {
  let current;
  try {
    current = await readFile(options.out, "utf8");
  } catch (error) {
    console.error(`FAIL ${options.out} is unreadable: ${error.message}`);
    process.exit(1);
  }
  if (current !== text) {
    console.error(`FAIL ${options.out} does not match the generator; run npm run wallets:mock`);
    process.exit(1);
  }
  console.log(`ok   ${options.out} matches the generator (${options.count} addresses)`);
  process.exit(0);
}

await writeFile(options.out, text);
console.log(`wrote ${options.count} addresses to ${options.out}`);
