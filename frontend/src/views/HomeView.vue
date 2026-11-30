<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import {
  CdxButton,
  CdxIcon,
  CdxInfoChip,
  CdxMessage,
  CdxProgressBar,
  CdxTab,
  CdxTabs,
} from '@wikimedia/codex'
import {
  cdxIconCheckAll,
  cdxIconSortVertical,
  cdxIconStar,
  cdxIconUserGroup,
} from '@wikimedia/codex-icons'
import { api } from '@/api'
import { useSession } from '@/stores/session'
import { formatDeadline, formatNumber } from '@/format'

const session = useSession()
const router = useRouter()

// One icon per voting method, on a colour distinct enough to tell round
// types apart at a glance across a whole page of cards.
const votingMethodBadges = {
  yesno: { icon: cdxIconCheckAll, class: 'round-badge-yesno' },
  rating: { icon: cdxIconStar, class: 'round-badge-rating' },
  rank: { icon: cdxIconSortVertical, class: 'round-badge-rank' },
  meeting: { icon: cdxIconUserGroup, class: 'round-badge-meeting' },
}

const rounds = ref([])

// The home page is for the judging still to do. A round is archived once
// it is finalized — its votes are frozen — or its whole campaign has been
// archived; those move to their own tab instead of crowding out the
// rounds that are still running.
const isArchived = (round) => round.state === 'finalized' || round.campaignArchived
const activeRounds = computed(() => rounds.value.filter((r) => !isArchived(r)))
const archivedRounds = computed(() => rounds.value.filter(isArchived))

const tab = ref('active')
const shown = computed(() => (tab.value === 'archived' ? archivedRounds.value : activeRounds.value))

/** What is actually waiting, so the greeting says something useful. */
const waiting = computed(() => {
  if (activeRounds.value.length === 0) {
    return 'Rounds you have been invited to judge'
  }

  const left = activeRounds.value.reduce((sum, r) => sum + (r.myProgress?.remaining ?? 0), 0)

  if (left === 0) {
    return 'You are up to date on every round.'
  }

  const open = activeRounds.value.filter((r) => r.acceptsVotes).length

  return `${formatNumber(left)} image${left === 1 ? '' : 's'} waiting across ` +
    `${open} open round${open === 1 ? '' : 's'}.`
})
const loading = ref(true)
const error = ref(null)

onMounted(async () => {
  try {
    const data = await api.get('/my/rounds')
    rounds.value = data.rounds
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <div class="page-head">
    <div>
      <h1 class="page-title">
        Welcome back, {{ session.user?.username }}
      </h1>
      <p class="page-subtitle">{{ waiting }}</p>
    </div>
    <CdxButton v-if="session.isOrganizer" @click="router.push({ name: 'campaigns' })">
      Manage campaigns
    </CdxButton>
  </div>

  <CdxMessage v-if="error" type="error">{{ error }}</CdxMessage>
  <CdxProgressBar v-if="loading" aria-label="Loading rounds" />

  <CdxTabs v-if="!loading && rounds.length" v-model:active="tab" framed class="home-tabs">
    <CdxTab name="active" :label="`Active rounds (${activeRounds.length})`" />
    <CdxTab name="archived" :label="`Archived (${archivedRounds.length})`" />
  </CdxTabs>

  <template v-if="loading" />

  <div v-else-if="tab === 'archived' && shown.length === 0" class="card empty">
    <p>No archived rounds yet. Rounds move here once they are finalized.</p>
  </div>

  <div v-else-if="shown.length === 0" class="card empty">
    <p>You are not currently a juror in any active round.</p>
    <CdxButton
      v-if="session.isOrganizer"
      action="progressive"
      weight="primary"
      @click="router.push({ name: 'campaigns' })"
    >
      Go to campaigns
    </CdxButton>
  </div>

  <!-- Cards rather than rows: each carries its own progress, and a juror
       scanning this page is choosing which round to work on. -->
  <div v-else class="round-cards">
    <div
      v-for="round in shown"
      :key="round.id"
      class="card round-card"
      :class="`method-${round.votingMethod}`"
    >
      <div class="row wrap round-card-head">
        <CdxInfoChip class="state-chip" :class="`state-${round.state}`">
          {{ round.state }}
        </CdxInfoChip>
        <span class="spacer"></span>
        <span class="muted round-card-method">{{ round.votingMethodLabel }}</span>
      </div>

      <div class="row round-card-title-row">
        <span
          v-if="votingMethodBadges[round.votingMethod]"
          class="round-badge"
          :class="votingMethodBadges[round.votingMethod].class"
        >
          <CdxIcon :icon="votingMethodBadges[round.votingMethod].icon" />
        </span>
        <div>
          <h2 class="round-card-title">{{ round.name }}</h2>
          <p class="muted round-card-campaign">{{ round.campaignName }}</p>
        </div>
      </div>

      <template v-if="round.myProgress">
        <div class="meter round-card-meter">
          <span :style="{ width: `${round.myProgress.percentComplete}%` }"></span>
        </div>
        <p class="round-card-progress">
          <strong>{{ round.myProgress.percentComplete }}%</strong>
          <span class="muted">
            — {{ formatNumber(round.myProgress.remaining) }} of
            {{ formatNumber(round.myProgress.expected) }} left to judge
          </span>
        </p>
      </template>

      <p v-if="round.details" class="muted round-card-details">{{ round.details }}</p>

      <div class="row round-card-foot">
        <span class="muted round-card-deadline">
          {{ formatDeadline(round.votingDeadline) }}
        </span>
        <span class="spacer"></span>
        <!-- A jury meeting has its own screen — a shared discussion and
             ranking, not the independent per-juror voting flow. Sending
             a meeting round through 'vote' landed a juror in the
             star-rating single-image view, which the round's method
             never actually uses. -->
        <CdxButton
          v-if="round.acceptsVotes"
          action="progressive"
          weight="primary"
          @click="router.push({
            name: round.votingMethod === 'meeting' ? 'meeting' : 'vote',
            params: { id: round.id },
          })"
        >
          {{
            round.votingMethod === 'meeting'
              ? 'Join meeting'
              : round.myProgress?.voted ? 'Continue judging' : 'Start judging'
          }}
        </CdxButton>
        <span v-else class="muted">{{ isArchived(round) ? 'Judging closed' : 'Not open for voting' }}</span>
      </div>
    </div>
  </div>
</template>

<style scoped>
.home-tabs {
  margin-bottom: var(--spacing-100);
}
</style>
