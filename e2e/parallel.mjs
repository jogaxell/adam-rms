/**
 * Runs the suite in several parts at once: npm run test:parallel [parts] [spec filters]
 *
 * The tests share two seeded businesses, so within one database they run one after the other. Each part gets a database
 * (<DB_DATABASE>_part1, ...) and a PHP server of its own. The database user has to be allowed to create databases.
 */
import { execFileSync, spawn } from "child_process";
import fs from "fs";
import os from "os";
import path from "path";
import { fileURLToPath } from "url";

const here = path.dirname(fileURLToPath(import.meta.url));
const args = process.argv.slice(2);
const parts = /^\d+$/.test(args[0] ?? "") ? Number(args.shift()) : Math.max(2, os.cpus().length + 1);
const database = process.env.DB_DATABASE ?? "db";
const port = Number(process.env.E2E_PORT ?? 8100);
const connect = { host: process.env.DB_HOSTNAME ?? "127.0.0.1", user: process.env.DB_USERNAME ?? "user", password: process.env.DB_PASSWORD ?? "pass", port: process.env.DB_PORT ?? "3306" };
if (!/^\w+$/.test(database)) throw new Error("DB_DATABASE must be a plain name");

const logs = path.join(here, "test-results", "logs");
fs.mkdirSync(logs, { recursive: true });
const started = Date.now();
// The files take very differently long, so there are more pieces than parts and each part takes the next one when it's done
const pieces = parts * 5;
let next = 1, passed = 0, failed = false;

function run(part, piece) {
  return new Promise((resolve) => {
    let output = "";
    const child = spawn("npx", ["playwright", "test", "--reporter=list", `--shard=${piece}/${pieces}`, "--pass-with-no-tests", ...args], {
      cwd: here,
      env: { ...process.env, DB_DATABASE: `${database}_part${part}`, E2E_PORT: String(port + part), E2E_PART: String(piece) },
    });
    const log = fs.createWriteStream(path.join(logs, `piece-${piece}.log`));
    for (const stream of [child.stdout, child.stderr]) stream.on("data", (data) => { log.write(data); output += data; });
    child.on("close", (code) => {
      const lines = output.split("\n").filter((line) => !line.includes("[WebServer]"));
      passed += Number(lines.map((line) => /^\s+(\d+) passed/.exec(line)?.[1]).filter(Boolean).pop() ?? 0);
      if (code !== 0) {
        failed = true;
        // Playwright's own summary: from "n failed" on
        const from = lines.findLastIndex((line) => /^\s+\d+ failed/.test(line));
        console.log([`Piece ${piece} failed (piece-${piece}.log)`, ...(from < 0 ? lines.slice(-20) : lines.slice(from))].join("\n").trimEnd());
      }
      resolve();
    });
  });
}

await Promise.all(Array.from({ length: parts }, async (_, index) => {
  const part = index + 1;
  execFileSync(process.env.PHP_BINARY ?? "php", ["-r", `$c = json_decode($argv[1], true); $db = new mysqli($c['host'], $c['user'], $c['password'], '', (int) $c['port']);
    $db->query("DROP DATABASE IF EXISTS $argv[2]"); $db->query("CREATE DATABASE $argv[2] CHARACTER SET utf8mb4");`, JSON.stringify(connect), `${database}_part${part}`], { stdio: "inherit" });
  while (next <= pieces) await run(part, next++);
}));
console.log(`${passed} passed${failed ? ", some failed" : ""} in ${((Date.now() - started) / 60000).toFixed(1)} min. Logs: ${logs}`);
process.exit(failed ? 1 : 0);
