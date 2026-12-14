<script setup>
import { RouterLink } from 'vue-router'
import { useSession } from '@/stores/session'

const session = useSession()

// The table of contents, in page order. Each id is a section below.
const sections = [
  { id: 'start', title: 'Getting started' },
  { id: 'judging', title: 'Judging a round' },
  { id: 'ranking', title: 'Ranking rounds' },
  { id: 'meeting', title: 'The jury meeting' },
  { id: 'organizers', title: 'Running rounds' },
  { id: 'leads', title: 'Campaigns' },
  { id: 'admins', title: 'Administration' },
  { id: 'lookup', title: 'Looking up a file' },
  { id: 'trouble', title: 'When something goes wrong' },
]

// Mirrors the shortcuts VoteView listens for.
const shortcuts = [
  { keys: ['Y', '↑'], action: 'Yes — keep the image', where: 'Yes/No rounds' },
  { keys: ['N', '↓'], action: 'No — reject the image', where: 'Yes/No rounds' },
  { keys: ['1', '…', '5'], action: 'Give that many stars (up to the round’s maximum)', where: 'Rating rounds' },
  { keys: ['S', '→'], action: 'Skip — come back to it later', where: 'Every round' },
]

// The round's life, as the state buttons on the round page move it.
const lifecycle = [
  { state: 'Draft', body: 'Just created. Configure it, add jurors and import its images.' },
  { state: 'Active', body: 'Jurors can vote. Activate needs the images imported first.' },
  { state: 'Paused', body: 'Voting is suspended; every vote cast so far is kept.' },
  { state: 'Finalized', body: 'Votes are frozen. Results can be published and the next round created.' },
]

const problems = [
  {
    q: '“The server did not respond (it may be busy or restarting).”',
    a: 'Snap already retried the request for you. Wait a moment and try again; if it keeps happening, report it with the time it happened.',
  },
  {
    q: 'A round I was invited to is not on My rounds.',
    a: 'Rounds still in draft are not shown to jurors. Ask the organizer to activate it. Finalized rounds, and rounds of archived campaigns, are under the Archived tab.',
  },
  {
    q: '“You are not a juror in this round.”',
    a: 'Jurors are matched by Wikimedia username. Check that you signed in with the same account the organizer invited.',
  },
  {
    q: 'I cannot change a round’s voting method or rating scale.',
    a: 'Once anyone has voted, the method and scale are locked: the scores already recorded would otherwise be read on a different scale. Create a new round instead.',
  },
  {
    q: 'Archive is refused for a campaign.',
    a: 'One of its rounds is still taking votes. Pause or finalize that round first — archiving would take it away from its jurors mid-judging.',
  },
  {
    q: 'I finalized a round by mistake.',
    a: 'An administrator can reopen it from the Archived tab of the admin dashboard, where finalized rounds are listed. It comes back paused, so voting does not restart until someone activates it. This is refused once a later round has been created from it.',
  },
]
</script>

<template>
  <div class="page-head">
    <div>
      <h1 class="page-title">Help</h1>
      <p class="page-subtitle">How to judge, run and publish a campaign in Snap</p>
    </div>
  </div>

  <div class="help-layout">
    <nav class="help-toc" aria-label="On this page">
      <p class="help-toc-title">On this page</p>
      <ol>
        <li v-for="s in sections" :key="s.id">
          <a :href="`#${s.id}`">{{ s.title }}</a>
        </li>
      </ol>
    </nav>

    <div class="help-body">
      <!-- Getting started -->
      <section id="start" class="card help-section">
        <h2>Getting started</h2>
        <p>
          Snap judges photographs entered in Wiki Loves campaigns on Wikimedia Commons.
          <template v-if="session.isAuthenticated">You are signed in as <strong>{{ session.user.username }}</strong>.</template>
          <template v-else>
            <RouterLink :to="{ name: 'login' }">Sign in</RouterLink> with your Wikimedia account — the
            same username you use on Commons. There is no separate password.
          </template>
        </p>

        <h3>How the work is organised</h3>
        <ul class="help-tree">
          <li><strong>Project</strong> — a contest family, such as Wiki Loves Earth.</li>
          <li><strong>Campaign</strong> — one edition of it, such as Wiki Loves Earth 2026 in India.</li>
          <li><strong>Round</strong> — one pass of judging over the campaign’s images. A campaign usually runs
            several, each narrowing the field, ending in a jury meeting.</li>
        </ul>

        <h3>Who does what</h3>
        <dl class="help-roles">
          <div><dt>Jury</dt><dd>Judges the images in the rounds they are invited to, and takes part in the jury meeting.</dd></div>
          <div><dt>Organizer</dt><dd>Runs one campaign’s rounds: creates them, imports images, invites jurors, publishes results.</dd></div>
          <div><dt>Lead</dt><dd>Runs a project: creates its campaigns and appoints their organizers.</dd></div>
          <div><dt>Admin</dt><dd>Creates projects, appoints leads, and manages accounts across the tool.</dd></div>
        </dl>
        <p class="muted">Each role covers only what it was granted for — organizing one campaign gives no say over another.</p>
      </section>

      <!-- Judging -->
      <section id="judging" class="card help-section">
        <h2>Judging a round</h2>
        <ol class="help-steps">
          <li>
            Open <RouterLink :to="{ name: 'my-rounds' }">My rounds</RouterLink>. Each card shows the round’s
            method, deadline and how many images you have left. Choose <em>Start judging</em> or
            <em>Continue judging</em>.
          </li>
          <li>
            Look at the image and give your verdict: <strong>Yes / No</strong>, or a number of
            <strong>stars</strong>, depending on the round. The next image appears straight away.
          </li>
          <li>
            Not sure yet? <strong>Skip</strong> it. Skipped images come back at the end of your queue rather
            than disappearing.
          </li>
          <li>
            Star an image as a <strong>favourite</strong> to find it again quickly; favourites have their own
            tab in the gallery view.
          </li>
          <li>
            Something wrong with the image itself — a possible copyright violation, the wrong contest, a
            duplicate, a watermark? Use the <strong>flag</strong> button above the image and say what is
            wrong. A flag is not a vote: an organizer reviews it and decides whether the image stays. You
            can change or withdraw your flag until they do.
          </li>
        </ol>

        <p>
          Add an optional <strong>comment</strong> in the panel beside the image — a few words on why. It
          is sent with your vote and shown to the organizers; they may include it on the public results
          page. On an image you already judged, edit the comment and choose <em>Save comment</em>.
        </p>

        <h3>Keyboard shortcuts</h3>
        <div class="table-scroll card help-table">
          <table>
            <thead><tr><th>Keys</th><th>Action</th><th>Applies to</th></tr></thead>
            <tbody>
              <tr v-for="s in shortcuts" :key="s.action">
                <td class="help-keys"><kbd v-for="k in s.keys" :key="k">{{ k }}</kbd></td>
                <td>{{ s.action }}</td>
                <td class="muted">{{ s.where }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <h3>Changing your mind</h3>
        <p>
          Switch to <strong>Gallery view</strong> (or choose <em>Edit previous votes</em>) to see every image
          in the round, sorted into <em>Unrated</em>, <em>Selected</em>, <em>Rejected</em> and
          <em>Favorites</em>. Open any of them to change your vote — until the round is paused, finalized or
          past its deadline.
        </p>

        <h3>Taking over from another juror</h3>
        <p>
          If an organizer gives you someone else’s seat, a notice says so. The votes they already cast are
          now recorded under your name and count towards the result, so review them in the gallery view and
          change any you disagree with.
        </p>
      </section>

      <!-- Ranking -->
      <section id="ranking" class="card help-section">
        <h2>Ranking rounds</h2>
        <p>
          In a ranking round you put the whole set in order, best first, rather than judging images one at a
          time. The images are shown as a numbered grid, a page of ranks at a time.
        </p>
        <ul>
          <li><strong>Drag</strong> an image to move it among the ranks on the page.</li>
          <li>Or <strong>type a rank</strong> on an image to send it straight to that position, even on another page.</li>
          <li><strong>Rearrange</strong> renumbers the whole set cleanly after you have moved things around.</li>
        </ul>
        <p class="muted">
          Two images can never share a rank. Open an image to add a comment on why it ranks where it does;
          comments are saved with your ranking. Snap confirms when the ranking has been saved.
        </p>
      </section>

      <!-- Meeting -->
      <section id="meeting" class="card help-section">
        <h2>The jury meeting</h2>
        <p>
          The last round is a meeting, where the jury agrees the final order together. It starts from the
          ranking the previous round produced.
        </p>
        <ol class="help-steps">
          <li><strong>Agreed ranking</strong> — the panel’s current shared order, with each juror’s earlier votes shown beside every image.</li>
          <li><strong>My ranking</strong> — propose your own order. Every juror’s proposal is kept side by side, so a disagreement is visible rather than overwritten by whoever saved last.</li>
          <li><strong>Conflicts</strong> — the images the panel disagrees about, worst first. Argue for a position, say whose proposal you back, and endorse other jurors’ opinions.</li>
          <li><strong>Discussion</strong> — comment on a single image or in the general thread; you can mention other images in a comment.</li>
        </ol>
        <p>
          The list, gallery and filmstrip views show the same ranking in different ways — pick whichever
          suits the screen you are on. An organizer finalizes the meeting when the panel is done, and can
          reopen it if the panel needs to revisit a decision.
        </p>
      </section>

      <!-- Organizers -->
      <section id="organizers" class="card help-section">
        <h2>Running rounds</h2>
        <p class="help-for">For organizers.</p>

        <h3>Create a round</h3>
        <p>On the campaign’s page choose <strong>Add Round</strong>, then set:</p>
        <dl class="help-defs">
          <div><dt>Vote method</dt><dd>Yes/No for a first pass over a large intake, Rating to score a shortlist, Ranking to order the finalists.</dd></div>
          <div><dt>Commons category</dt><dd>Where the round’s images come from. Snap checks the category and shows how many files it holds before importing.</dd></div>
          <div><dt>Jurors</dt><dd>Wikimedia usernames. They do not need to have signed in before.</dd></div>
          <div><dt>Quorum</dt><dd>How many jurors must see each image. Snap shares the images out so every one gets that many votes, with the load spread evenly. 0 means every juror sees every image.</dd></div>
          <div><dt>Voting deadline</dt><dd>Optional. Voting closes automatically when it passes.</dd></div>
          <div><dt>Directions</dt><dd>Shown to jurors at the top of the round.</dd></div>
          <div><dt>File settings</dt><dd>Disqualify files below a resolution, outside an upload-date window, of a file type you have not accepted (SVG drawings or GIFs in a photo contest, say), or uploaded by the campaign’s jurors, organizers, coordinators or maintainers; and choose what jurors are shown — filename, link, resolution, uploader.</dd></div>
        </dl>

        <h3>Run it</h3>
        <ol class="help-lifecycle">
          <li v-for="(s, i) in lifecycle" :key="s.state">
            <span class="help-lifecycle-step">{{ i + 1 }}</span>
            <div><strong>{{ s.state }}</strong><p>{{ s.body }}</p></div>
          </li>
        </ol>
        <p>
          The round page shows progress overall and per juror. If a juror cannot continue, use
          <strong>Replace</strong> beside their name to hand their seat, and the work already done, to someone else.
        </p>

        <h3>Review images</h3>
        <p>
          The <strong>Image review</strong> panel at the bottom of the round page is where single images are
          dealt with by hand:
        </p>
        <ul>
          <li><strong>Flagged</strong> — images jurors reported, with each juror’s reason. <em>Disqualify</em> the image, or <em>Keep it</em> to dismiss the flags.</li>
          <li><strong>Disqualified</strong> — everything excluded and why, by a rule or by an organizer. <em>Requalify</em> brings an image back.</li>
          <li><strong>Find an image</strong> — search the round by file name to disqualify or requalify any one file.</li>
        </ul>
        <p class="muted">
          Your decision sticks: editing the round’s file settings re-runs the rules, but never on an image
          you decided by hand. Votes on a disqualified image are kept but no longer count. Once a round is
          finalized its images are read-only.
        </p>

        <h3>After finalizing</h3>
        <dl class="help-defs">
          <div><dt>View results</dt><dd>The round’s images in result order, with vote counts, averages and the jurors’ comments. A jury meeting’s results are in the order the panel agreed.</dd></div>
          <div><dt>Download results / entries</dt><dd>The results as CSV, comments included, or the list of entries as plain text.</dd></div>
          <div><dt>Create next round</dt><dd>Carry forward the images that met your criteria — a minimum number of accept votes, a minimum average score, or the top N. The dialog shows how many images qualify before you create it.</dd></div>
          <div><dt>Open jury meeting</dt><dd>Start the final meeting from this round, optionally discussing only the top N.</dd></div>
          <div><dt>Winners wikitext</dt><dd>Enter the number of winners to download a ready-made Commons gallery, with captions from each file’s description. A file without a description gets a visible placeholder to fill in.</dd></div>
        </dl>
      </section>

      <!-- Leads -->
      <section id="leads" class="card help-section">
        <h2>Campaigns</h2>
        <p class="help-for">For project leads.</p>
        <ol class="help-steps">
          <li>Choose <strong>New campaign</strong> on the Campaigns page and pick the project it belongs to.</li>
          <li>
            Give it a name. Its <strong>URL name</strong> fills in from the name — the campaign’s page will be
            <code>/campaigns/&lt;url-name&gt;</code>. Change it now if you like; changing it later breaks links
            people have already shared.
          </li>
          <li>
            A campaign-wide source is optional: each round normally imports from its own category, so the
            campaign is a container for its rounds.
          </li>
          <li>
            On the campaign page, list its <strong>organizers, coordinators and maintainers</strong>. Rounds use
            these lists to disqualify the organizing team’s own uploads, when their file settings ask for it.
          </li>
        </ol>
        <h3>Publishing the results</h3>
        <p>
          Once a round is finalized, the <strong>Public results</strong> panel on the campaign page publishes a
          results page anyone can read at <code>/results/&lt;url-name&gt;</code>, listed under
          <RouterLink :to="{ name: 'public-reports' }">Results</RouterLink>. It shows the winners from the last
          finalized round — normally the jury meeting — with their captions from Commons, each round’s
          figures, and who organized and judged the campaign. Choose how many winners to show and whether to
          include the jurors’ comments.
        </p>
        <p class="muted">
          The page is a snapshot: it does not change when the rounds do. <em>Republish</em> rebuilds it from the
          rounds as they are now, and <em>Unpublish</em> takes it down.
        </p>

        <h3>The campaign’s activity</h3>
        <p>
          The <strong>Activity</strong> panel at the bottom of the campaign page lists everything done to the
          campaign, its rounds and their images — who did it and when — for the people running it.
        </p>

        <h3>Archiving</h3>
        <p>
          When a campaign is over, choose <strong>Archive</strong> on its page. It and its rounds move to the
          Archived tabs, out of everyone’s working lists, and nothing is deleted. <strong>Restore from
          archive</strong> brings it back.
        </p>
      </section>

      <!-- Admins -->
      <section id="admins" class="card help-section">
        <h2>Administration</h2>
        <p class="help-for">For admins, on the <RouterLink :to="{ name: 'admin' }">Administration</RouterLink> page.</p>
        <dl class="help-defs">
          <div><dt>Projects</dt><dd>Create projects and appoint their leads. A project needs a lead before campaigns can be created in it.</dd></div>
          <div><dt>Users</dt><dd>Change roles, grant a role on a particular project or campaign, block accounts, and create local accounts for people who cannot sign in with Wikimedia. A local account’s password is shown once, when it is made.</dd></div>
          <div><dt>Campaigns, Rounds, Archived</dt><dd>Everything in the tool in one place: close, archive, restore or delete campaigns, change round states, and reopen a round finalized by mistake.</dd></div>
          <div><dt>Activity</dt><dd>A log of who did what and when. Hover over an entry’s time for the exact moment.</dd></div>
        </dl>
      </section>

      <!-- File lookup -->
      <section id="lookup" class="card help-section">
        <h2>Looking up a file</h2>
        <p>
          <RouterLink :to="{ name: 'file-lookup' }">File lookup</RouterLink> shows which campaigns and rounds a
          Commons file was entered in and how it did. Type its name, with or without <code>File:</code>, or paste
          its Commons link.
        </p>
        <p class="muted">
          Anyone can see campaigns whose results are published. Signed in, you also see the campaigns you
          organize, with the file’s place and votes in each round.
        </p>
      </section>

      <!-- Troubleshooting -->
      <section id="trouble" class="card help-section">
        <h2>When something goes wrong</h2>
        <details v-for="p in problems" :key="p.q" class="help-faq">
          <summary>{{ p.q }}</summary>
          <p>{{ p.a }}</p>
        </details>
        <p class="muted" style="margin-top: var(--spacing-100)">
          Still stuck? Use <em>Report a problem</em> at the bottom of every page.
        </p>
      </section>
    </div>
  </div>
</template>

<style scoped>
.help-layout {
  display: grid;
  grid-template-columns: 13rem minmax(0, 1fr);
  gap: var(--spacing-200);
  align-items: start;
}

.help-toc {
  position: sticky;
  top: var(--spacing-100);
  font-size: var(--font-size-small);
}

.help-toc-title {
  margin: 0 0 var(--spacing-50);
  font-size: 0.75rem;
  font-weight: var(--font-weight-bold);
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--color-subtle);
}

.help-toc ol {
  list-style: none;
  margin: 0;
  padding: 0;
  border-left: 2px solid var(--border-color-subtle);
}

.help-toc a {
  display: block;
  padding: var(--spacing-25) var(--spacing-75);
  margin-left: -2px;
  border-left: 2px solid transparent;
  color: var(--color-base);
  text-decoration: none;
}

.help-toc a:hover {
  color: var(--color-progressive);
  border-left-color: var(--border-color-progressive);
}

.help-body {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-150);
  min-width: 0;
}

.help-section {
  /* Anchored sections land with room above them rather than flush against
     the top of the window. */
  scroll-margin-top: var(--spacing-150);
  line-height: 1.6;
}

.help-section h2 {
  margin: 0 0 var(--spacing-75);
  font-size: var(--font-size-x-large);
}

.help-section h3 {
  margin: var(--spacing-150) 0 var(--spacing-50);
  font-size: var(--font-size-medium);
}

.help-section p {
  margin: 0 0 var(--spacing-75);
}

.help-section ul,
.help-section ol {
  margin: 0 0 var(--spacing-75);
  padding-left: var(--spacing-150);
}

.help-section li + li {
  margin-top: var(--spacing-35, 0.375rem);
}

.help-for {
  display: inline-block;
  padding: var(--spacing-12) var(--spacing-50);
  border-radius: 999px;
  background-color: var(--background-color-progressive-subtle);
  color: var(--color-progressive);
  font-size: var(--font-size-small);
  font-weight: var(--font-weight-bold);
}

.help-tree {
  list-style: none;
  padding-left: 0 !important;
  border-left: 3px solid var(--border-color-progressive);
}

.help-tree li {
  padding-left: var(--spacing-100);
}

.help-tree li:nth-child(2) {
  margin-left: var(--spacing-100);
}

.help-tree li:nth-child(3) {
  margin-left: var(--spacing-200);
}

.help-roles,
.help-defs {
  display: grid;
  gap: var(--spacing-50);
  margin: 0 0 var(--spacing-75);
}

.help-roles > div,
.help-defs > div {
  display: grid;
  grid-template-columns: 11rem minmax(0, 1fr);
  gap: var(--spacing-100);
  padding: var(--spacing-50) 0;
  border-bottom: 1px solid var(--border-color-subtle);
}

.help-roles > div:last-child,
.help-defs > div:last-child {
  border-bottom: 0;
}

.help-roles dt,
.help-defs dt {
  font-weight: var(--font-weight-bold);
}

.help-roles dd,
.help-defs dd {
  margin: 0;
}

.help-steps li::marker {
  color: var(--color-progressive);
  font-weight: var(--font-weight-bold);
}

.help-table {
  margin-bottom: var(--spacing-75);
}

.help-keys {
  white-space: nowrap;
}

kbd {
  display: inline-block;
  min-width: 1.5em;
  margin-right: 0.25rem;
  padding: 0.05rem 0.4rem;
  border: 1px solid var(--border-color-base);
  border-bottom-width: 2px;
  border-radius: 4px;
  background-color: var(--background-color-base);
  font-family: var(--font-family-monospace);
  font-size: 0.8125rem;
  text-align: center;
}

.help-lifecycle {
  list-style: none;
  padding-left: 0 !important;
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(11rem, 100%), 1fr));
  gap: var(--spacing-75);
}

.help-lifecycle li {
  display: flex;
  gap: var(--spacing-50);
  margin: 0 !important;
  padding: var(--spacing-75);
  border: 1px solid var(--border-color-subtle);
  border-radius: 8px;
  background-color: var(--background-color-neutral-subtle);
}

.help-lifecycle p {
  margin: var(--spacing-25) 0 0;
  font-size: var(--font-size-small);
  color: var(--color-subtle);
  line-height: 1.45;
}

.help-lifecycle-step {
  flex: none;
  display: grid;
  place-items: center;
  width: 1.5rem;
  height: 1.5rem;
  border-radius: 50%;
  background-color: var(--background-color-progressive);
  color: var(--color-inverted-fixed, #fff);
  font-size: 0.75rem;
  font-weight: var(--font-weight-bold);
}

.help-faq {
  border-bottom: 1px solid var(--border-color-subtle);
}

.help-faq summary {
  padding: var(--spacing-75) 0;
  font-weight: var(--font-weight-bold);
  cursor: pointer;
}

.help-faq summary:hover {
  color: var(--color-progressive);
}

.help-faq p {
  margin: 0 0 var(--spacing-75);
  color: var(--color-subtle);
}

code {
  font-family: var(--font-family-monospace);
  font-size: 0.875em;
  padding: 0.05rem 0.3rem;
  border-radius: 4px;
  background-color: var(--background-color-interactive-subtle);
}

/* On a narrow screen the contents list sits above the sections instead
   of beside them, and definitions stack under their term. */
@media (max-width: 55rem) {
  .help-layout {
    grid-template-columns: 1fr;
  }

  .help-toc {
    position: static;
  }

  .help-toc ol {
    display: flex;
    flex-wrap: wrap;
    gap: var(--spacing-25) var(--spacing-50);
    border-left: 0;
  }

  .help-toc a {
    margin-left: 0;
    padding: var(--spacing-25) var(--spacing-50);
    border: 1px solid var(--border-color-subtle);
    border-radius: 999px;
    background-color: var(--background-color-base);
  }

  .help-roles > div,
  .help-defs > div {
    grid-template-columns: 1fr;
    gap: var(--spacing-12);
  }
}
</style>
