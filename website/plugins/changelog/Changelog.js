import releases from "@generated/changelog/default/releases.json";
import TOC from "@theme/TOC";
import clsx from "clsx";
import React from "react";

import styles from "./styles.module.css";

/** The release notes of every version, rendered inside the Changelog doc of a docs version */
export default function Changelog() {
  // One table of contents entry per minor version, leading to its newest release: an entry per
  // release makes a list longer than the window
  const newestOfMinor = new Map();

  for (const { version } of releases) {
    const minor = version.split(".").slice(0, 2).join(".");

    if (!newestOfMinor.has(minor)) {
      newestOfMinor.set(minor, version);
    }
  }

  const toc = [...newestOfMinor].map(([minor, version]) => ({ value: minor, id: version, level: 2 }));
  const listed = new Set(newestOfMinor.values());

  return (
    <div className="row">
      <div className="col col--9">
        {releases.map(({ version, date, url, html }) => (
          <section key={version}>
            {/* The table of contents highlights the last `anchor` heading passed, so only its own entries are one */}
            <h2 id={version} className={clsx(styles.release, listed.has(version) && "anchor")}>
              {version}
              <a className="hash-link" href={`#${version}`} title={`Direct link to ${version}`} />
            </h2>
            <p>
              <time dateTime={date}>{date}</time> · <a href={url}>Release on GitHub</a>
            </p>
            {/* GitHub has already rendered and sanitized the notes */}
            <div dangerouslySetInnerHTML={{ __html: html }} />
          </section>
        ))}
      </div>
      {/* The doc hides its own table of contents: its headings come from the releases, not from Markdown */}
      <div className="col col--3">
        <TOC toc={toc} />
      </div>
    </div>
  );
}
