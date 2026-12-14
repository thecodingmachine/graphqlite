import Heading from "@theme/Heading";
import Layout from "@theme/Layout";
import TOC from "@theme/TOC";
import React from "react";

import styles from "./styles.module.css";

export default function Changelog({ releases }) {
  const toc = releases.map(({ version }) => ({ value: version, id: version, level: 2 }));

  return (
    <Layout title="Changelog" description="The release notes of every GraphQLite version">
      <main className="container container--fluid margin-vert--lg">
        <div className={`row ${styles.wrapper}`}>
          <div className="col col--8">
            <article className="markdown">
              <Heading as="h1">Changelog</Heading>
              {releases.map(({ version, date, url, html }) => (
                <section key={version}>
                  <Heading as="h2" id={version}>{version}</Heading>
                  <p>
                    <time dateTime={date}>{date}</time> · <a href={url}>Release on GitHub</a>
                  </p>
                  {/* GitHub has already rendered and sanitized the notes */}
                  <div dangerouslySetInnerHTML={{ __html: html }} />
                </section>
              ))}
            </article>
          </div>
          <div className="col col--2">
            <TOC toc={toc} />
          </div>
        </div>
      </main>
    </Layout>
  );
}
