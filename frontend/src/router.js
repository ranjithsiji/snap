import { createRouter, createWebHistory } from 'vue-router'
import { useSession } from '@/stores/session'

const routes = [
  // Public: someone arriving at the tool should be told what it is, not
  // asked to log in before they can find out.
  {
    path: '/',
    name: 'home',
    component: () => import('@/views/LandingView.vue'),
    meta: { public: true },
  },
  {
    path: '/my-rounds',
    name: 'my-rounds',
    component: () => import('@/views/HomeView.vue'),
  },
  { path: '/login', name: 'login', component: () => import('@/views/LoginView.vue'), meta: { public: true } },

  // Public: describes the tool to people who have not logged in, and is
  // where the Toolforge tool listing points.
  // Public, like About: a juror should be able to read how judging works
  // before they have signed in for the first time.
  // Published results are public: the point of a results page is that
  // anyone can read it.
  { path: '/results', name: 'public-reports', component: () => import('@/views/PublicReportsView.vue'), meta: { public: true } },
  {
    path: '/results/:slug',
    name: 'public-report',
    component: () => import('@/views/PublicReportView.vue'),
    props: true,
    meta: { public: true },
  },
  // Public: what it shows widens with what the viewer may see.
  { path: '/files', name: 'file-lookup', component: () => import('@/views/FileLookupView.vue'), meta: { public: true } },
  { path: '/help', name: 'help', component: () => import('@/views/HelpView.vue'), meta: { public: true } },
  { path: '/about', name: 'about', component: () => import('@/views/AboutView.vue'), meta: { public: true } },

  // Organizer (read) and administrator (write)
  {
    path: '/projects',
    name: 'projects',
    component: () => import('@/views/ProjectListView.vue'),
  },
  {
    path: '/projects/:id',
    name: 'project',
    component: () => import('@/views/ProjectView.vue'),
    props: true,
  },
  {
    path: '/campaigns',
    name: 'campaigns',
    component: () => import('@/views/CampaignListView.vue'),
    meta: { role: 'organizer' },
  },
  {
    path: '/campaigns/new',
    name: 'campaign-new',
    component: () => import('@/views/CampaignFormView.vue'),
    // A lead runs the campaigns inside their project, so they create them
    // too. This said 'administrator', which was stricter than the API has
    // ever been and hid the page from the people who use it most.
    meta: { role: 'lead' },
  },
  {
    path: '/campaigns/:id',
    name: 'campaign',
    component: () => import('@/views/CampaignView.vue'),
    props: true,
    meta: { role: 'organizer' },
  },
  {
    // Creating a campaign is an lead's job and running it
    // one needs to correct its name or source without waiting on them.
    path: '/campaigns/:id/edit',
    name: 'campaign-edit',
    component: () => import('@/views/CampaignFormView.vue'),
    props: true,
    meta: { role: 'lead' },
  },
  {
    path: '/campaigns/:campaignId/rounds/new',
    name: 'round-new',
    component: () => import('@/views/RoundFormView.vue'),
    props: true,
    meta: { role: 'organizer' },
  },
  {
    path: '/rounds/:id',
    name: 'round',
    component: () => import('@/views/RoundView.vue'),
    props: true,
    meta: { role: 'organizer' },
  },
  {
    path: '/rounds/:id/edit',
    name: 'round-edit',
    component: () => import('@/views/RoundFormView.vue'),
    props: true,
    meta: { role: 'organizer' },
  },
  {
    path: '/rounds/:id/results',
    name: 'round-results',
    component: () => import('@/views/ResultsView.vue'),
    props: true,
    meta: { role: 'organizer' },
  },

  {
    path: '/admin',
    name: 'admin',
    component: () => import('@/views/AdminView.vue'),
    meta: { role: 'administrator' },
  },

  // Juror
  {
    path: '/meetings/:id',
    name: 'meeting',
    component: () => import('@/views/MeetingView.vue'),
    props: true,
  },
  {
    // A full-screen, one-image-at-a-time view of the meeting: a film
    // strip to move between images, and every juror's remarks on
    // whichever one is open. MeetingView's own tabs cover the shared
    // ranking and the general discussion; this is for looking hard at
    // one photograph and what the panel said about it.
    path: '/meetings/:id/images/:imageId',
    name: 'meeting-image',
    component: () => import('@/views/MeetingImageView.vue'),
    props: true,
  },
  {
    // Editing a juror's own proposed ranking, full screen — the same
    // gallery-with-position-boxes pattern an ordinary ranking round
    // uses, rather than a cramped dialog listing every image in a
    // single narrow column.
    path: '/meetings/:id/rank',
    name: 'meeting-rank',
    component: () => import('@/views/MeetingRankView.vue'),
    props: true,
  },
  {
    path: '/vote/:id',
    name: 'vote',
    component: () => import('@/views/VoteView.vue'),
    props: true,
  },

  { path: '/:pathMatch(.*)*', name: 'not-found', component: () => import('@/views/NotFoundView.vue'), meta: { public: true } },
]

export const router = createRouter({
  history: createWebHistory(),
  routes,
})

router.beforeEach(async (to) => {
  const session = useSession()

  // The session is resolved once, on first navigation.
  if (!session.loaded) {
    await session.load()
  }

  // An already-signed-in visitor landing on /login (a stale tab, a
  // bookmarked link) has nothing to do there — send them to their
  // dashboard instead of showing the sign-in form over their own session.
  if (to.name === 'login' && session.isAuthenticated) {
    return { name: 'my-rounds' }
  }

  if (to.meta.public) {
    return true
  }

  if (!session.isAuthenticated) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }

  // Keyed to what the store actually exposes. These previously tested
  // session.isAdmin and session.isCoordinator against meta.role values of
  // 'administrator' and 'organizer' — neither the properties nor the
  // values matched, so every role check passed and the admin pages were
  // reachable by any signed-in user. The server refuses the underlying
  // requests regardless; this keeps the menu honest.
  const guards = {
    administrator: session.isAdministrator,
    lead: session.isLead,
    organizer: session.isOrganizer,
    jury: session.isJuror,
  }

  if (to.meta.role !== undefined && guards[to.meta.role] === false) {
    return { name: 'my-rounds' }
  }

  return true
})
