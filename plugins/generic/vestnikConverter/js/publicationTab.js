(() => {
    const labels = pkp.const.VESTNIK_CONVERTER;
    const label = labels.tabLabel;
    const component = 'VestnikConverterPublicationTab';
    const tabKey = 'vestnikConverter';

    pkp.registry.registerComponent(component, {
        template: `
            <PkpButton v-if="shortcut" @click="openTab">{{ labels.convert }}</PkpButton>
            <PkpPanel v-else :title="labels.tabLabel">
                <div class="space-y-4 p-4">
                    <label class="block">
                        <span class="mb-1 block font-medium">{{ labels.sourceLabel }}</span>
                        <select
                            v-model="sourceId"
                            class="block w-full max-w-lg rounded border border-light p-2"
                            :disabled="!sources.length || busy || job.status === 'running'"
                        >
                            <option value="" disabled>{{ labels.sourcePlaceholder }}</option>
                            <option v-for="source in sources" :key="source.id" :value="source.id">
                                {{ source.name }} (#{{ source.id }})
                            </option>
                        </select>
                    </label>
                    <p v-if="!sources.length">{{ labels.noSources }}</p>
                    <p v-if="!canStart">{{ labels.productionOnly }}</p>
                    <label class="block">
                        <span class="mb-1 block font-medium">{{ labels.mode }}</span>
                        <select v-model="mode" class="block w-full max-w-lg rounded border border-light p-2" :disabled="busy || job.status === 'running'">
                            <option value="draft">{{ labels.draftMode }}</option>
                            <option value="issue">{{ labels.issueMode }}</option>
                        </select>
                    </label>
                    <div v-if="mode === 'issue'" class="space-y-2">
                        <p>{{ labels.issueHelp }}</p>
                        <p v-if="issueError" role="alert">{{ issueError }}</p>
                        <template v-if="issueDetails">
                            <p>{{ issueSummary }}</p>
                            <p v-if="issueDetails.doi">{{ labels.issueDoiLabel }} {{ issueDetails.doi }}</p>
                        </template>
                    </div>
                    <PkpButton
                        :disabled="!canStart || !sourceId || busy || job.status === 'running' || (mode === 'issue' && !issueDetails)"
                        @click="start"
                    >{{ mode === 'issue' ? labels.issueMode : labels.convert }}</PkpButton>
                    <p v-if="labels[job.status]" role="status">{{ labels[job.status] }}</p>
                    <p v-if="job.message" role="status">{{ job.message }} {{ job.detail }}</p>
                    <p v-if="error" role="alert">{{ error }}</p>
                    <section class="space-y-3 border-t pt-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-semibold">{{ labels.history }}</h3>
                            <a class="underline" :href="labels.journalUrl">{{ labels.journal }}</a>
                        </div>
                        <p v-if="historyError" role="alert">{{ labels.requestError }}</p>
                        <p v-else-if="!history.length && !historyBusy">{{ labels.emptyHistory }}</p>
                        <ul class="space-y-3">
                            <li v-for="entry in history" :key="entry.id" class="space-y-1 border-b pb-3">
                                <p>
                                    {{ entry.sourceName || labels.sourceLabel }} (#{{ entry.sourceId }})
                                    · {{ labels[entry.status] }}
                                </p>
                                <p v-if="entry.createdAt">{{ labels.createdAt }} {{ formatDate(entry.createdAt) }}</p>
                                <p v-if="entry.finishedAt">{{ labels.finishedAt }} {{ formatDate(entry.finishedAt) }}</p>
                                <p v-if="entry.publicationId">{{ labels.publicationVersion }} {{ entry.publicationId }}</p>
                                <p v-if="entry.message">{{ entry.message }} {{ entry.detail }}</p>
                                <ul v-if="entry.results.length || entry.hasLog" style="display: flex; flex-wrap: wrap; gap: 0.5rem 1rem">
                                    <li v-for="name in entry.results" :key="name">
                                        <a class="underline" :href="resultUrl(entry.id, name)">{{ name }}</a>
                                    </li>
                                    <li v-if="entry.hasLog">
                                        <a class="underline" :href="resultUrl(entry.id, 'log.txt')">{{ labels.downloadLog }}</a>
                                    </li>
                                </ul>
                            </li>
                        </ul>
                        <div class="flex gap-2">
                            <PkpButton v-if="historyPage > 1" :disabled="historyBusy" @click="loadHistory(historyPage - 1)">
                                {{ labels.previous }}
                            </PkpButton>
                            <PkpButton v-if="historyHasMore" :disabled="historyBusy" @click="loadHistory(historyPage + 1)">
                                {{ labels.next }}
                            </PkpButton>
                        </div>
                    </section>
                </div>
            </PkpPanel>
        `,
        props: {
            sources: {type: Array, default: () => []},
            submissionId: {type: Number, required: true},
            publicationId: Number,
            canStart: Boolean,
            shortcut: Boolean,
        },
        data() {
            return {
                labels, sourceId: '', job: {}, busy: true, error: '', timer: null, closed: false,
                mode: 'draft', issueDetails: null, issueError: '', issueRequest: 0,
                history: [], historyPage: 1, historyHasMore: false, historyBusy: true, historyError: false,
            };
        },
        computed: {
            issueSummary() {
                const details = this.issueDetails;
                const pages = details.last_page ? `${details.first_page}–${details.last_page}` : details.first_page;
                return labels.issueSummary
                    .replace('%year%', details.year)
                    .replace('%volume%', details.volume)
                    .replace('%issue%', details.issue)
                    .replace('%pages%', pages);
            },
        },
        watch: {
            mode: 'loadIssueDetails',
            publicationId: 'loadIssueDetails',
        },
        mounted() {
            if (!this.shortcut) {
                this.refresh();
                this.loadHistory(1);
            }
        },
        beforeUnmount() {
            this.closed = true;
            clearTimeout(this.timer);
        },
        methods: {
            openTab() {
                pkp.registry.getPiniaStore('workflow').navigateToMenu(`publication_${tabKey}`);
            },
            endpoint() {
                return `${labels.apiUrl.replace(/\/$/, '')}/${this.submissionId}`;
            },
            resultUrl(jobId, name) {
                return `${this.endpoint()}/results/${jobId}/${encodeURIComponent(name)}`;
            },
            formatDate(date) {
                return new Date(date).toLocaleString(document.documentElement.lang);
            },
            async loadHistory(page) {
                this.historyBusy = true;
                this.historyError = false;
                try {
                    const response = await fetch(`${this.endpoint()}/history?page=${page}`, {
                        headers: {'Accept': 'application/json'},
                    });
                    if (!response.ok) {
                        throw new Error(labels.requestError);
                    }
                    const result = await response.json();
                    this.history = result.items;
                    this.historyPage = page;
                    this.historyHasMore = result.hasMore;
                } catch (error) {
                    this.historyError = true;
                } finally {
                    this.historyBusy = false;
                }
            },
            async loadIssueDetails() {
                const request = ++this.issueRequest;
                this.issueDetails = null;
                this.issueError = '';
                if (this.mode !== 'issue') {
                    return;
                }
                try {
                    const version = this.publicationId ? `?publicationId=${encodeURIComponent(this.publicationId)}` : '';
                    const response = await fetch(`${this.endpoint()}/issueLayout${version}`, {
                        headers: {'Accept': 'application/json'},
                    });
                    const details = await response.json();
                    if (request === this.issueRequest && !this.closed) {
                        if (response.ok) {
                            this.issueDetails = details;
                        } else {
                            this.issueError = details.message || labels.requestError;
                        }
                    }
                } catch {
                    if (request === this.issueRequest && !this.closed) {
                        this.issueError = labels.requestError;
                    }
                }
            },
            async refresh() {
                try {
                    const response = await fetch(this.endpoint(), {headers: {'Accept': 'application/json'}});
                    if (!response.ok) {
                        throw new Error(labels.requestError);
                    }
                    const previousStatus = this.job.status;
                    this.job = await response.json();
                    if (previousStatus === 'running' && this.job.status !== 'running' && this.historyPage === 1) {
                        this.loadHistory(1);
                    }
                    this.error = '';
                    if (this.job.sourceId && !this.sourceId && this.sources.some((file) => file.id === this.job.sourceId)) {
                        this.sourceId = this.job.sourceId;
                    }
                } catch (error) {
                    this.error = labels.requestError;
                } finally {
                    this.busy = false;
                    this.scheduleRefresh();
                }
            },
            scheduleRefresh() {
                if (!this.closed && this.job.status === 'running') {
                    this.timer = setTimeout(() => this.refresh(), 10000);
                }
            },
            async start() {
                this.busy = true;
                this.error = '';
                try {
                    const response = await fetch(this.endpoint(), {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-Token': labels.csrfToken,
                        },
                        body: JSON.stringify({sourceId: this.sourceId, publicationId: this.publicationId, mode: this.mode}),
                    });
                    const result = await response.json();
                    if (!response.ok) {
                        throw new Error(result.message || labels.requestError);
                    }
                    this.job = result;
                    this.loadHistory(1);
                    this.scheduleRefresh();
                } catch (error) {
                    this.error = error.message || labels.requestError;
                } finally {
                    this.busy = false;
                }
            },
        },
    });

    pkp.registry.storeExtendFn('workflow', 'getMenuItems', (items, {submission}) => {
        if (!submission?.vestnikConverterSources) {
            return items;
        }
        const entry = {
            key: `publication_${tabKey}`,
            label,
            state: {
                primaryMenuItem: 'publication',
                secondaryMenuItem: tabKey,
                title: label,
            },
        };
        const publication = items.find((item) => item.key === 'publication');
        if (publication) {
            const jatsIndex = publication.items.findIndex((item) => item.key === 'publication_jats');
            publication.items.splice(jatsIndex < 0 ? publication.items.length : jatsIndex, 0, entry);
        } else {
            items.push(entry);
        }
        return items;
    });

    pkp.registry.storeExtendFn('workflow', 'getPrimaryItems', (items, {selectedMenuState, submission, selectedPublication}) => {
        const sources = submission?.vestnikConverterSources;
        if (!sources) {
            return items;
        }

        const production = pkp.const.WORKFLOW_STAGE_ID_PRODUCTION;
        const props = {
            sources,
            submissionId: submission.id,
            publicationId: selectedPublication?.id,
            canStart: submission.stageId === production,
        };
        if (selectedMenuState.secondaryMenuItem === tabKey) {
            return [{component, props}];
        }
        if (selectedMenuState.stageId === production && props.canStart) {
            return [...items, {component, props: {...props, shortcut: true}}];
        }
        return items;
    });
})();
