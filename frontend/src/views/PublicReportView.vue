<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { CdxMessage, CdxProgressBar } from '@wikimedia/codex'
import { api } from '@/api'
import { formatDate, formatNumber } from '@/format'

/**
 * A campaign's published results, readable by anyone. The page shows the
 * snapshot stored when the organizers published it, not live data.
 */
const props = defineProps({ slug: { type: String, required: true } })

const report = ref(null)
const loading = ref(true)
const error = ref(null)

onMounted(async () => {
  try {
    report.value = (await api.get(`/public/reports/${encodeURIComponent(props.slug)}`)).report
  } catch (e) {
    error.value = e.status === 404 ? 'These results have not been published.' : e.message
  } finally {
    loading.value = false
  }
})

const data = computed(() => report.value?.data ?? null)
const podium = computed(() => data.value?.winners.slice(0, 3) ?? [])
const rest = computed(() => data.value?.winners.slice(3) ?? [])

const methodClass = (method) => `method-${method}`
const placeLabel = (n) => ['1st', '2nd', '3rd'][n - 1] ?? `${n}th`
</script>

<template>
  <CdxProgressBar v-if="loading" aria-label="Loading results" />
  <CdxMessage v-else-if="error" type="error">{{ error }}</CdxMessage>

  <article v-else-if="data" class="report">
    <header class="report-hero">
      <RouterLink :to="{ name: 'public-reports' }" class="report-back">All results</RouterLink>
      <!-- A standalone campaign has no project; then only its year, if any. -->
      <p v-if="data.campaign.project || data.campaign.year" class="report-project">
        <template v-if="data.campaign.project">{{ data.campaign.project }}</template><!-- the year, unless the
        project's name already carries it --><template
          v-if="data.campaign.year && !String(data.campaign.project ?? '').includes(String(data.campaign.year))"
        ><template v-if="data.campaign.project"> · </template>{{ data.campaign.year }}</template>
      </p>
      <h1 class="report-title">{{ data.campaign.name }}</h1>
      <p v-if="data.campaign.description" class="report-description">{{ data.campaign.description }}</p>

      <dl class="report-figures">
        <div class="accent-blue"><dt>Entries</dt><dd>{{ formatNumber(data.summary.entries) }}</dd></div>
        <div class="accent-teal"><dt>Rounds</dt><dd>{{ formatNumber(data.summary.rounds) }}</dd></div>
        <div class="accent-purple"><dt>Jurors</dt><dd>{{ formatNumber(data.summary.jurors) }}</dd></div>
        <div class="accent-pink"><dt>Votes</dt><dd>{{ formatNumber(data.summary.votes) }}</dd></div>
      </dl>
    </header>

    <!-- Winners -->
    <section class="report-section">
      <h2 class="report-heading">Winners</h2>
      <p class="muted report-sub">From {{ data.winnersRound.name }} ({{ data.winnersRound.methodLabel }})</p>

      <div class="report-podium">
        <figure v-for="w in podium" :key="w.title" class="report-winner" :class="`place-${w.position}`">
          <a :href="w.descriptionUrl" target="_blank" rel="noopener" class="report-winner-image">
            <img :src="w.thumbUrl" :alt="w.caption ?? w.name" loading="lazy" />
            <span class="report-place">{{ placeLabel(w.position) }}</span>
          </a>
          <figcaption>
            <p v-if="w.caption" class="report-caption">{{ w.caption }}</p>
            <a :href="w.descriptionUrl" target="_blank" rel="noopener" class="report-file">{{ w.name }}</a>
            <span class="muted report-by">
              by {{ w.uploader ?? 'unknown' }}<template v-if="w.scoreLabel"> · {{ w.scoreLabel }}</template>
            </span>
            <ul v-if="w.comments.length" class="report-comments">
              <li v-for="(c, i) in w.comments" :key="i">“{{ c.comment }}” <span class="muted">— {{ c.juror }}</span></li>
            </ul>
          </figcaption>
        </figure>
      </div>

      <ol v-if="rest.length" class="report-list" :start="4">
        <li v-for="w in rest" :key="w.title" class="report-list-item">
          <a :href="w.descriptionUrl" target="_blank" rel="noopener">
            <img :src="w.thumbUrl" :alt="w.caption ?? w.name" loading="lazy" />
          </a>
          <div>
            <span class="report-list-place">{{ placeLabel(w.position) }}</span>
            <a :href="w.descriptionUrl" target="_blank" rel="noopener" class="report-file">{{ w.name }}</a>
            <p v-if="w.caption" class="report-caption">{{ w.caption }}</p>
            <span class="muted report-by">
              by {{ w.uploader ?? 'unknown' }}<template v-if="w.scoreLabel"> · {{ w.scoreLabel }}</template>
            </span>
            <ul v-if="w.comments.length" class="report-comments">
              <li v-for="(c, i) in w.comments" :key="i">“{{ c.comment }}” <span class="muted">— {{ c.juror }}</span></li>
            </ul>
          </div>
        </li>
      </ol>
    </section>

    <!-- Rounds -->
    <section class="report-section">
      <h2 class="report-heading">How it was judged</h2>
      <ol class="report-timeline">
        <li v-for="(r, i) in data.rounds" :key="i" class="report-stage" :class="methodClass(r.method)">
          <span class="report-stage-dot"></span>
          <div class="report-stage-head">
            <strong>{{ r.name }}</strong>
            <span class="method-pill">{{ r.methodLabel }}</span>
          </div>
          <p class="muted report-stage-meta">
            {{ formatNumber(r.entries) }} entries
            <template v-if="r.disqualified"> · {{ formatNumber(r.disqualified) }} disqualified</template>
            · {{ r.jurors }} juror(s)
            <template v-if="r.method !== 'meeting'"> · {{ formatNumber(r.votes) }} votes · quorum {{ r.quorum }}</template>
            <template v-if="r.derivedFrom"> · continued from {{ r.derivedFrom }}</template>
          </p>
        </li>
      </ol>
    </section>

    <!-- People -->
    <section class="report-section report-people">
      <div v-if="data.organizers.length">
        <h2 class="report-heading">Organized by</h2>
        <p>{{ data.organizers.join(', ') }}</p>
      </div>
      <div v-if="data.jurors.length">
        <h2 class="report-heading">Jury</h2>
        <p>{{ data.jurors.join(', ') }}</p>
      </div>
    </section>

    <footer class="muted report-footer">
      Published {{ formatDate(report.publishedAt) }} by {{ report.publishedBy }} · Judged with Snap
    </footer>
  </article>
</template>

<style scoped>
.report {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-200);
}

.report-hero {
  position: relative;
  padding: var(--spacing-200) var(--spacing-200) var(--spacing-150);
  border-radius: 16px;
  color: #fff;
  background-image:
    radial-gradient(40rem 18rem at 100% 0%, color-mix(in srgb, var(--accent-purple) 55%, transparent), transparent 70%),
    linear-gradient(120deg, var(--snap-bar), var(--snap-bar-end));
  overflow: hidden;
}

.report-back {
  color: rgba(255, 255, 255, 0.8);
  font-size: var(--font-size-small);
}

.report-project {
  margin: var(--spacing-100) 0 0;
  font-size: 0.8125rem;
  font-weight: var(--font-weight-bold);
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--accent-teal);
}

.report-title {
  margin: var(--spacing-25) 0 0;
  font-size: clamp(1.75rem, 4vw, 2.75rem);
  line-height: 1.15;
}

.report-description {
  max-width: 48rem;
  margin: var(--spacing-75) 0 0;
  color: rgba(255, 255, 255, 0.85);
}

.report-figures {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(8rem, 100%), 1fr));
  gap: var(--spacing-75);
  margin: var(--spacing-150) 0 0;
}

.report-figures > div {
  padding: var(--spacing-75) var(--spacing-100);
  border-radius: 10px;
  background-color: rgba(255, 255, 255, 0.1);
  border-top: 3px solid var(--accent);
}

.report-figures dt {
  font-size: 0.75rem;
  letter-spacing: 0.05em;
  text-transform: uppercase;
  color: rgba(255, 255, 255, 0.75);
}

.report-figures dd {
  margin: 0;
  font-size: var(--font-size-xx-large);
  font-weight: var(--font-weight-bold);
}

.report-heading {
  margin: 0;
  font-size: var(--font-size-x-large);
}

.report-sub {
  margin: var(--spacing-25) 0 var(--spacing-100);
}

/* Winners: first place wide, second and third beside it. */
.report-podium {
  display: grid;
  grid-template-columns: 2fr 1fr 1fr;
  gap: var(--spacing-125);
  align-items: start;
}

.report-winner {
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-75);
}

.report-winner-image {
  position: relative;
  display: block;
  border-radius: 12px;
  overflow: hidden;
  box-shadow: 0 4px 16px var(--snap-shadow);
}

.report-winner-image img {
  display: block;
  width: 100%;
  aspect-ratio: 4 / 3;
  object-fit: cover;
}

.place-1 .report-winner-image img {
  aspect-ratio: 3 / 2;
}

.report-place {
  position: absolute;
  top: var(--spacing-75);
  left: var(--spacing-75);
  padding: 0.15rem 0.65rem;
  border-radius: 999px;
  color: #1b1b1b;
  font-weight: var(--font-weight-bold);
  font-size: var(--font-size-small);
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.25);
}

.place-1 .report-place { background: linear-gradient(135deg, #ffe27a, #f0b32e); }
.place-2 .report-place { background: linear-gradient(135deg, #f1f3f5, #b9c0c8); }
.place-3 .report-place { background: linear-gradient(135deg, #f3c9a0, #c98a4f); }

.report-caption {
  margin: 0;
  line-height: 1.45;
}

.report-file {
  display: block;
  font-size: var(--font-size-small);
  font-weight: var(--font-weight-bold);
  color: var(--color-link);
  text-decoration: none;
  overflow-wrap: anywhere;
}

.report-by {
  font-size: var(--font-size-small);
}

.report-comments {
  margin: var(--spacing-50) 0 0;
  padding: var(--spacing-50) var(--spacing-75);
  list-style: none;
  border-left: 3px solid var(--accent-purple);
  background-color: var(--accent-purple-bg);
  border-radius: 0 8px 8px 0;
  font-size: var(--font-size-small);
  font-style: italic;
}

.report-comments li + li {
  margin-top: var(--spacing-25);
}

.report-list {
  list-style: none;
  margin: var(--spacing-150) 0 0;
  padding: 0;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(22rem, 100%), 1fr));
  gap: var(--spacing-100);
}

.report-list-item {
  display: grid;
  grid-template-columns: 7rem minmax(0, 1fr);
  gap: var(--spacing-75);
  padding: var(--spacing-75);
  border: 1px solid var(--border-color-subtle);
  border-radius: 10px;
  background-color: var(--background-color-base);
}

.report-list-item img {
  width: 7rem;
  height: 5.25rem;
  object-fit: cover;
  border-radius: 6px;
  display: block;
}

.report-list-place {
  font-size: 0.75rem;
  font-weight: var(--font-weight-bold);
  color: var(--color-subtle);
}

/* Rounds: one rail, each stage in its method's colour. */
.report-timeline {
  list-style: none;
  margin: var(--spacing-100) 0 0;
  padding: 0 0 0 1.5rem;
  position: relative;
}

.report-timeline::before {
  content: '';
  position: absolute;
  left: 0.3rem;
  top: 0.5rem;
  bottom: 0.5rem;
  width: 2px;
  background-image: linear-gradient(180deg, var(--accent-teal), var(--accent-pink), var(--accent-blue), var(--accent-purple));
}

.report-stage {
  position: relative;
  padding: var(--spacing-50) 0 var(--spacing-100);
}

.report-stage-dot {
  position: absolute;
  left: -1.5rem;
  top: 0.8rem;
  width: 0.7rem;
  height: 0.7rem;
  border-radius: 50%;
  background-color: var(--accent-bg);
  border: 2px solid var(--accent);
}

.report-stage-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-50);
}

.report-stage-meta {
  margin: var(--spacing-25) 0 0;
  font-size: var(--font-size-small);
}

.report-people {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(18rem, 100%), 1fr));
  gap: var(--spacing-150);
}

.report-people p {
  margin: var(--spacing-50) 0 0;
}

.report-footer {
  padding-top: var(--spacing-100);
  border-top: 1px solid var(--border-color-subtle);
  font-size: var(--font-size-small);
}

@media (max-width: 55rem) {
  .report-podium {
    grid-template-columns: 1fr 1fr;
  }

  .place-1 {
    grid-column: 1 / -1;
  }
}

@media (max-width: 640px) {
  .report-hero {
    padding: var(--spacing-150) var(--spacing-125);
  }

  .report-podium {
    grid-template-columns: 1fr;
  }
}
</style>
