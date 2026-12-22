import { execFileSync, spawn } from 'node:child_process';
import { cpSync, mkdirSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

export const repositoryRoot = fileURLToPath(new URL('../..', import.meta.url)).replace(/\/$/, '');

export const COLUMNS = 100;
const ROWS = 60;

// PHPStan prints absolute paths and wraps lines by their length, so it has to be the same everywhere
const PROJECT = '/tmp/shop';

function createProject() {
	rmSync(PROJECT, { recursive: true, force: true });
	cpSync(new URL('shop', import.meta.url), PROJECT, { recursive: true });
	mkdirSync(`${PROJECT}/vendor/bin`);
	symlinkSync(`${repositoryRoot}/bin/phpstan`, `${PROJECT}/vendor/bin/phpstan`);
	mkdirSync(`${PROJECT}/tmp`);

	mkdirSync(`${PROJECT}/many`);
	writeFileSync(`${PROJECT}/many/functions.php`, `<?php\n${Array.from({ length: 1050 }, (_, i) => `missing_${i + 1}();\n`).join('')}`);
	mkdirSync(`${PROJECT}/big`);
	writeFileSync(`${PROJECT}/big/config.php`, `<?php\n/* ${'x'.repeat(600_000)} */\nreturn [];\n`);
}

/** Runs the command in a pseudo-terminal and returns everything it printed. */
export async function capture({ command, env = {}, cwd = '.', before, mask, until }) {
	createProject();

	const options = {
		cwd: `${PROJECT}/${cwd}`,
		// nothing else is inherited: PHPStan prints something else in CI and for agents
		env: {
			PATH: `${PROJECT}/vendor/bin:${process.env.PATH}`,
			...(process.env.LD_LIBRARY_PATH === undefined ? {} : { LD_LIBRARY_PATH: process.env.LD_LIBRARY_PATH }),
			HOME: PROJECT,
			TMPDIR: `${PROJECT}/tmp`,
			TERM: 'xterm-256color',
			COLORTERM: 'truecolor',
			LANG: 'C.UTF-8',
			...env,
		},
	};
	if (before !== undefined) {
		execFileSync('bash', ['-c', before], options);
	}

	// script comes from util-linux. Its input stays open, otherwise it would type ^D to the terminal.
	const child = spawn('script', ['--quiet', '--flush', '--command', `stty cols ${COLUMNS} rows ${ROWS}; ${command}`, '/dev/null'], options);
	const chunks = [];
	child.stdout.on('data', (chunk) => chunks.push(chunk));
	child.stderr.on('data', (chunk) => chunks.push(chunk));
	await new Promise((resolve, reject) => {
		child.on('error', reject);
		child.on('close', resolve);
	});

	let output = Buffer.concat(chunks).toString();
	if (mask !== undefined) {
		output = output.replaceAll(typeof mask[0] === 'string' ? mask[0] : new RegExp(mask[0], 'g'), mask[1]);
	}
	if (until !== undefined) {
		if (!output.includes(until)) {
			throw new Error(`The output does not contain "${until}":\n${output}`);
		}
		output = `${output.slice(0, output.indexOf(until))}…\r\n\r\n`;
	}

	return output;
}
