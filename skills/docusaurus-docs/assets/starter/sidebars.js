// @ts-check

/** @type {import('@docusaurus/plugin-content-docs').SidebarsConfig} */
export default {
  docs: [
    { type: 'doc', id: 'index', label: 'Overview' },
    { type: 'doc', id: 'get-started', label: 'Get started' },
    {
      type: 'category',
      label: 'How-to guides',
      items: [{ type: 'doc', id: 'restore-a-file', label: 'Restore a file' }],
    },
    {
      type: 'category',
      label: 'Reference',
      items: [{ type: 'doc', id: 'ferry-sync', label: 'ferry sync' }],
    },
    {
      type: 'category',
      label: 'Help',
      items: [{ type: 'doc', id: 'troubleshoot', label: 'Troubleshoot syncing' }],
    },
  ],
};
