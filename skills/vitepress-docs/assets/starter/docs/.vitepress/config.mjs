import { defineConfig } from 'vitepress';

// Where the site is served from. VitePress writes this into every link and file
// address, so a wrong value means a page with no styles. DocUp serves a version at
// /en/<version>/ and tells the build the version's name. Anywhere else, set
// DOCS_BASE_URL, or leave it out for a site at the top of its own address.
const version = process.env.DOCUP_VERSION_NAME?.toLowerCase().replace(/[^a-z0-9._-]+/g, '-');
const base = process.env.DOCS_BASE_URL ?? (version ? `/en/${version}/` : '/');

export default defineConfig({
  title: 'Ferry user guide',
  description: 'How to install and use Ferry.',
  lang: 'en-GB',

  base,

  // The default, stated: a dead link stops the build.
  ignoreDeadLinks: false,

  themeConfig: {
    sidebar: [
      { text: 'Overview', link: '/' },
      { text: 'Get started', link: '/get-started' },
      { text: 'How-to guides', items: [{ text: 'Restore a file', link: '/restore-a-file' }] },
      { text: 'Reference', items: [{ text: 'ferry sync', link: '/ferry-sync' }] },
      { text: 'Help', items: [{ text: 'Troubleshoot syncing', link: '/troubleshoot' }] },
    ],
    outline: [2, 3],
  },
});
