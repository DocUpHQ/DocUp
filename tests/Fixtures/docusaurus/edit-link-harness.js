// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0
'use strict';
// §8.4.7 (RM-245): the Docusaurus preset's configuration wrapper, checked
// offline against the shapes of configuration Docusaurus accepts.
// Usage: node edit-link-harness.js <wrapper.cjs>. Each case builds a throwaway
// site under $DOCUP_WORK_DIR, because a build container's root is read-only.
const fs = require('fs');
const path = require('path');
const assert = require('assert');

const wrapper = path.resolve(process.argv[2]);
// A directory of its own, with a name nobody can guess or create first.
const base = fs.mkdtempSync(path.join(process.env.DOCUP_WORK_DIR || require('os').tmpdir(), 'docusaurus-sites-'));
let failures = 0;

function site(name, files) {
  const dir = path.join(base, name, 'docs-site');
  fs.rmSync(path.join(base, name), { recursive: true, force: true });
  for (const [file, contents] of Object.entries(files)) {
    fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true });
    fs.writeFileSync(path.join(dir, file), contents);
  }
  return dir;
}

async function load(dir, config, template, address) {
  const copy = path.join(dir, 'node_modules/.cache/docup/docusaurus.config.cjs');
  fs.mkdirSync(path.dirname(copy), { recursive: true });
  fs.copyFileSync(wrapper, copy);
  process.env.DOCUP_CONFIGURATION = path.join(dir, config);
  process.env.DOCUP_EDIT_URL_TEMPLATE = template === undefined
    ? 'https://github.com/docup/fixture/edit/release/$HOME/{path}' : template;
  process.env.DOCUP_REPOSITORY_PATH = path.dirname(dir);
  process.env.DOCUP_BASE_PATH = address || '';
  process.chdir(dir);
  for (const key of Object.keys(require.cache)) {
    if (key.startsWith(base)) delete require.cache[key];
  }
  return require(copy)();
}

async function check(name, fn) {
  try {
    await fn();
    console.log('ok   ' + name);
  } catch (error) {
    failures++;
    console.log('FAIL ' + name + ': ' + error.message);
  }
}

const DOC = { versionDocsDirPath: 'docs', docPath: 'intro.md' };
const LINK = 'https://github.com/docup/fixture/edit/release/$HOME/docs-site/docs/intro.md';

(async () => {
  await check('the fixture: classic docs get the link, a disabled blog stays off', async () => {
    const dir = site('fixture', {
      'package.json': '{"name":"fixture"}',
      'docusaurus.config.js': "module.exports = { title: 'Fixture', presets: [['classic', { docs: { routeBasePath: '/' }, blog: false }]] };",
    });
    const config = await load(dir, 'docusaurus.config.js');
    const [name, options] = config.presets[0];
    assert.strictEqual(name, 'classic');
    assert.strictEqual(options.docs.routeBasePath, '/');
    assert.strictEqual(options.docs.editUrl(DOC), LINK);
    assert.strictEqual(options.blog, false);
    assert.strictEqual(config.title, 'Fixture');
  });

  await check('a function and an async function', async () => {
    for (const body of ["module.exports = () => ({ presets: ['classic'] });",
      "module.exports = async () => ({ presets: ['classic'] });"]) {
      const dir = site('function', { 'package.json': '{}', 'docusaurus.config.js': body });
      const config = await load(dir, 'docusaurus.config.js');
      const [name, options] = config.presets[0];
      assert.strictEqual(name, 'classic');
      assert.strictEqual(options.docs.editUrl(DOC), LINK);
      assert.strictEqual(options.blog.editUrl({ blogDirPath: 'blog', blogPath: '2026-01-01-post.md' }),
        'https://github.com/docup/fixture/edit/release/$HOME/docs-site/blog/2026-01-01-post.md');
    }
  });

  await check('a transpiled default export', async () => {
    const dir = site('esm', {
      'package.json': '{}',
      'docusaurus.config.js': "exports.__esModule = true; exports.default = { presets: [['@docusaurus/preset-classic', {}]] };",
    });
    const config = await load(dir, 'docusaurus.config.js');
    assert.strictEqual(config.presets[0][1].docs.editUrl(DOC), LINK);
  });

  await check("the repository's own editUrl is replaced; other presets and plugins are untouched", async () => {
    const dir = site('override', {
      'package.json': '{}',
      'docusaurus.config.js': "module.exports = { presets: [['classic', { docs: { editUrl: 'https://elsewhere.invalid/' } }], ['other', { x: 1 }]],"
        + " plugins: ['some-plugin', ['@docusaurus/plugin-content-docs', { id: 'api', path: 'api' }], 'content-blog', () => ({ name: 'inline' })] };",
    });
    const config = await load(dir, 'docusaurus.config.js');
    assert.strictEqual(config.presets[0][1].docs.editUrl(DOC), LINK);
    assert.deepStrictEqual(config.presets[1], ['other', { x: 1 }]);
    assert.strictEqual(config.plugins[0], 'some-plugin');
    assert.strictEqual(config.plugins[1][1].id, 'api');
    assert.strictEqual(config.plugins[1][1].editUrl({ versionDocsDirPath: 'api', docPath: 'a/b.md' }),
      'https://github.com/docup/fixture/edit/release/$HOME/docs-site/api/a/b.md');
    assert.strictEqual(config.plugins[2][0], 'content-blog');
    assert.strictEqual(typeof config.plugins[2][1].editUrl, 'function');
    assert.strictEqual(typeof config.plugins[3], 'function');
  });

  await check("Bitbucket's ?mode=edit survives", async () => {
    const dir = site('bitbucket', { 'package.json': '{}', 'docusaurus.config.js': "module.exports = { presets: ['classic'] };" });
    const config = await load(dir, 'docusaurus.config.js', 'https://bitbucket.org/team/repo/src/main/{path}?mode=edit');
    assert.strictEqual(config.presets[0][1].docs.editUrl(DOC), 'https://bitbucket.org/team/repo/src/main/docs-site/docs/intro.md?mode=edit');
  });

  await check('a configuration that throws while being rewritten is returned as written, with a warning', async () => {
    const dir = site('throws', {
      'package.json': '{}',
      'docusaurus.config.js': "const c = { title: 'Kept' }; Object.defineProperty(c, 'presets', { enumerable: true, get() { throw new Error('boom'); } }); module.exports = c;",
    });
    const warnings = [];
    const warn = console.warn;
    console.warn = (message) => warnings.push(message);
    try {
      const config = await load(dir, 'docusaurus.config.js');
      assert.strictEqual(config.title, 'Kept');
      assert.ok(warnings.length === 1 && warnings[0].includes('[DocUp]') && warnings[0].includes('boom'), JSON.stringify(warnings));
    } finally {
      console.warn = warn;
    }
  });

  await check("Docusaurus's own loader is used when the site can reach it", async () => {
    const dir = site('loader', {
      'package.json': '{}',
      'docusaurus.config.ts': 'this is not JavaScript',
      'node_modules/@docusaurus/utils/package.json': '{"name":"@docusaurus/utils","main":"index.js"}',
      'node_modules/@docusaurus/utils/index.js': "exports.loadFreshModule = async (p) => { if (!p.endsWith('docusaurus.config.ts')) throw new Error(p); return { presets: ['classic'] }; };",
    });
    const config = await load(dir, 'docusaurus.config.ts');
    assert.strictEqual(config.presets[0][1].docs.editUrl(DOC), LINK);
  });

  await check("an ES module, where Docusaurus's loader is out of reach", async () => {
    const dir = site('module', {
      'package.json': '{}',
      'docusaurus.config.mjs': "export default { title: 'Module', presets: [['classic', { blog: false }]] };",
    });
    const config = await load(dir, 'docusaurus.config.mjs');
    assert.strictEqual(config.title, 'Module');
    assert.strictEqual(config.presets[0][1].docs.editUrl(DOC), LINK);
  });

  await check('§8.7.11: the address wins over the baseUrl the repository wrote, and only where there is one', async () => {
    const dir = site('address', { 'package.json': '{}', 'docusaurus.config.js': "module.exports = { baseUrl: '/elsewhere/', presets: ['classic'] };" });
    const told = await load(dir, 'docusaurus.config.js', undefined, '/handbook/en/main/');
    assert.strictEqual(told.baseUrl, '/handbook/en/main/');
    assert.strictEqual(told.presets[0][1].docs.editUrl(DOC), LINK);
    assert.strictEqual((await load(dir, 'docusaurus.config.js')).baseUrl, '/elsewhere/');
    // A repository on no known host has an address and no edit links.
    const plain = await load(dir, 'docusaurus.config.js', '', '/en/main/');
    assert.strictEqual(plain.baseUrl, '/en/main/');
    assert.deepStrictEqual(plain.presets, ['classic']);
  });

  await check('the address is set although the edit links could not be', async () => {
    const dir = site('address-throws', {
      'package.json': '{}',
      'docusaurus.config.js': "module.exports = { presets: [['classic', { get docs() { throw new Error('boom'); } }]] };",
    });
    const warn = console.warn;
    console.warn = () => {};
    try {
      assert.strictEqual((await load(dir, 'docusaurus.config.js', undefined, '/en/main/')).baseUrl, '/en/main/');
    } finally {
      console.warn = warn;
    }
  });

  await check('a page path is never read as a replacement pattern', async () => {
    const dir = site('pattern', { 'package.json': '{}', 'docusaurus.config.js': "module.exports = { presets: ['classic'] };" });
    const config = await load(dir, 'docusaurus.config.js');
    assert.strictEqual(config.presets[0][1].docs.editUrl({ versionDocsDirPath: 'docs', docPath: "a$&b$'c.md" }),
      "https://github.com/docup/fixture/edit/release/$HOME/docs-site/docs/a$&b$'c.md");
  });

  fs.rmSync(base, { recursive: true, force: true });
  console.log(failures === 0 ? 'all passed' : failures + ' failed');
  process.exit(failures === 0 ? 0 : 1);
})();
