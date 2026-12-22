// @ts-check
import { themes } from 'prism-react-renderer';

// Where the site is served from. Docusaurus writes this into every link and file
// address, so a wrong value means a page with no styles. DocUp serves a version at
// /en/<version>/ and tells the build the version's name. Anywhere else, set
// DOCS_BASE_URL, or leave it out for a site at the top of its own address.
const version = process.env.DOCUP_VERSION_NAME?.toLowerCase().replace(/[^a-z0-9._-]+/g, '-');
const base = process.env.DOCS_BASE_URL ?? (version ? `/en/${version}/` : '/');

/** @type {import('@docusaurus/types').Config} */
export default {
  title: 'Ferry user guide',
  tagline: 'How to install and use Ferry.',
  favicon: 'img/favicon.svg',
  url: 'https://docs.example.com',
  baseUrl: base,
  trailingSlash: true,

  // A broken link or anchor stops the build.
  onBrokenLinks: 'throw',
  onBrokenAnchors: 'throw',
  markdown: { hooks: { onBrokenMarkdownLinks: 'throw', onBrokenMarkdownImages: 'throw' } },

  presets: [
    ['classic', { docs: { routeBasePath: '/', sidebarPath: './sidebars.js' }, blog: false }],
  ],
  themeConfig: {
    navbar: { title: 'Ferry' },
    prism: { theme: themes.github, darkTheme: themes.dracula, additionalLanguages: ['bash', 'powershell'] },
  },
};
