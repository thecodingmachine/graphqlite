const { parentPort, workerData } = require('node:worker_threads');

fetchReleases(workerData.repository).then((releases) => parentPort.postMessage(releases));


async function fetchReleases(repository) {
  const headers = {
    Accept: 'application/vnd.github.html+json',
    'X-GitHub-Api-Version': '2022-11-28',
    'User-Agent': 'graphqlite-website',
  };

  if (process.env.GITHUB_TOKEN) {
    headers.Authorization = `Bearer ${process.env.GITHUB_TOKEN}`;
  }

  const perPage = 100;
  const releases = [];

  for (let page = 1; ; page++) {
    const response = await fetch(
      `https://api.github.com/repos/${repository}/releases?per_page=${perPage}&page=${page}`,
      { headers },
    );

    if (!response.ok) {
      throw new Error(
        `The changelog is built from the GitHub releases, and GitHub answered ${response.status} `
        + `${response.statusText}. Set GITHUB_TOKEN if the unauthenticated rate limit is used up.`,
      );
    }

    const batch = await response.json();
    releases.push(...batch);

    if (batch.length < perPage) {
      return releases;
    }
  }
}
