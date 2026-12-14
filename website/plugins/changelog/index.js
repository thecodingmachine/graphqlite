const path = require('node:path');
const { Worker } = require('node:worker_threads');

/**
 * Builds the /changelog page from the GitHub releases, the only place release notes are written
 *
 * The notes are fetched as the HTML GitHub renders, not as Markdown: Docusaurus parses Markdown as
 * MDX, where a stray `<` or `{` in a release body fails the site build.
 */
module.exports = function changelogPlugin(context) {
  const { organizationName, projectName, baseUrl } = context.siteConfig;

  return {
    name: 'changelog',

    async loadContent() {
      const releases = await fetchReleases(`${organizationName}/${projectName}`);

      return releases
        // A token with write access is also given the drafts
        .filter((release) => !release.draft)
        .map((release) => ({
          version: release.tag_name.replace(/^v/, ''),
          date: release.published_at.slice(0, 10),
          url: release.html_url,
          html: nestHeadings(release.body_html ?? ''),
        }))
        .sort((a, b) => compareVersions(b.version, a.version));
    },

    async contentLoaded({ content, actions }) {
      const releases = await actions.createData('releases.json', JSON.stringify(content));

      actions.addRoute({
        path: `${baseUrl}changelog`,
        component: '@site/plugins/changelog/Changelog.js',
        modules: { releases },
        exact: true,
      });
    },
  };
};


/**
 * Runs the request on a worker thread, where it has an event loop of its own
 *
 * Docusaurus blocks the main thread for tens of seconds while it loads the docs of every version,
 * and GitHub resets a TLS handshake left waiting that long.
 */
function fetchReleases(repository) {
  return new Promise((resolve, reject) => {
    const worker = new Worker(path.join(__dirname, 'fetchReleases.js'), { workerData: { repository } });

    worker.once('message', resolve);
    worker.once('error', reject);
  });
}


/** Moves each heading in a release's notes one level down, so it sits beneath the release's own heading. */
function nestHeadings(html) {
  return html.replace(/<(\/?)h([1-6])\b/g, (_, slash, level) => `<${slash}h${Math.min(6, Number(level) + 1)}`);
}


/** Orders versions numerically, with a pre-release (`9.0.0-beta1`) before the release it leads to. */
function compareVersions(a, b) {
  const [coreA, preReleaseA] = a.split(/-(.*)/s);
  const [coreB, preReleaseB] = b.split(/-(.*)/s);
  const partsA = coreA.split('.').map(Number);
  const partsB = coreB.split('.').map(Number);

  for (let index = 0; index < Math.max(partsA.length, partsB.length); index++) {
    const difference = (partsA[index] ?? 0) - (partsB[index] ?? 0);

    if (difference !== 0) {
      return difference;
    }
  }

  if (preReleaseA === undefined || preReleaseB === undefined) {
    return (preReleaseA === undefined ? 1 : 0) - (preReleaseB === undefined ? 1 : 0);
  }

  return preReleaseA.localeCompare(preReleaseB, undefined, { numeric: true });
}
