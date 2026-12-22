// @ts-check
import starlight from '@astrojs/starlight';
import { defineConfig } from 'astro/config';
import starlightLinksValidator from 'starlight-links-validator';

// Where the site is served from. Astro writes this into every link and file
// address, so a wrong value means a page with no styles. When DocUp builds the
// site, DocUp sets it. Anywhere else, set DOCS_BASE_URL, or leave it out for a
// site at the top of its own address.
const base = process.env.DOCS_BASE_URL ?? '/';

export default defineConfig({
  site: 'https://docs.example.com',

  base,
  trailingSlash: 'always',

  integrations: [
    starlight({
      title: 'Ferry user guide',
      description: 'How to install and use Ferry.',
      // Checks links written from the root, such as /get-started/. It does not check
      // relative ones: run check_site.py from the writing-docs skill for those.
      plugins: [starlightLinksValidator({ errorOnRelativeLinks: false })],
      sidebar: [
        { label: 'Overview', slug: 'index' },
        { label: 'Get started', slug: 'get-started' },
        { label: 'How-to guides', items: [{ label: 'Restore a file', slug: 'restore-a-file' }] },
        { label: 'Reference', items: [{ label: 'ferry sync', slug: 'ferry-sync' }] },
        { label: 'Help', items: [{ label: 'Troubleshoot syncing', slug: 'troubleshoot' }] },
      ],
    }),
  ],
});
