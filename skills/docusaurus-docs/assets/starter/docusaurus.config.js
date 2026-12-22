// @ts-check
import { themes } from 'prism-react-renderer';

// Where the site is served from. Docusaurus writes this into every link and file
// address, so a wrong value means a page with no styles. When DocUp builds the
// site, DocUp sets it. Anywhere else, set DOCS_BASE_URL, or leave it out for a
// site at the top of its own address.
const base = process.env.DOCS_BASE_URL ?? '/';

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
