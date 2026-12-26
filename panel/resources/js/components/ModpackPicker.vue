<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import PageLink from '@/components/PageLink.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import type { Modpack, PackPlatform } from '@/lib/servers';
import { lookup, search, versions as versionsRoute } from '@/routes/modpacks';

type Pack = Modpack & { description: string; downloads: number };

const props = defineProps<{
    curseforge: boolean;
    initial?: Modpack | null;
    error?: string;
}>();

const platform = defineModel<PackPlatform>('platform', {
    required: true,
});

const platforms = [
    { value: 'MODRINTH', label: 'Modrinth' },
    { value: 'AUTO_CURSEFORGE', label: 'CurseForge' },
    { value: 'FTBA', label: 'FTB' },
] as const;

// FTB has no page address that can be built from what the search returns.
const pageOf = (project: string) =>
    ({
        MODRINTH: `https://modrinth.com/modpack/${project}`,
        AUTO_CURSEFORGE: `https://www.curseforge.com/minecraft/modpacks/${project}`,
        FTBA: null,
    })[platform.value];

const platformLabel = computed(
    () => platforms.find((option) => option.value === platform.value)!.label,
);

// The same names and page size as App\Services\Modpacks.
const sorts = [
    { value: 'relevance', label: 'Relevance' },
    { value: 'downloads', label: 'Downloads' },
    { value: 'newest', label: 'Newest' },
    { value: 'updated', label: 'Recently updated' },
] as const;
const PAGE = 20;

const query = ref('');
const sort = ref<(typeof sorts)[number]['value']>('relevance');
const packs = ref<Pack[]>([]);
// Whether the catalogue may hold more than is listed: the last page came back full.
const more = ref(false);
const loading = ref(false);
const message = ref('');
const picked = ref<Modpack | null>(props.initial ?? null);
const link = ref('');

let latestSearch = 0;

// With `next` the following page is added to the list; without it the list starts over.
const load = async (next = false) => {
    const current = ++latestSearch;

    // Without a key there is nothing to ask CurseForge; the form says so instead.
    if (platform.value === 'AUTO_CURSEFORGE' && !props.curseforge) {
        packs.value = [];
        more.value = false;
        loading.value = false;

        return;
    }

    const offset = next ? packs.value.length : 0;
    loading.value = true;
    message.value = '';

    try {
        const response = await fetch(
            search.url({
                query: {
                    platform: platform.value,
                    q: query.value,
                    sort: sort.value,
                    offset,
                },
            }),
            { headers: { Accept: 'application/json' } },
        );
        const body = await response.json();

        // A slower, older search must not overwrite a newer one.
        if (current === latestSearch) {
            const found: Pack[] = response.ok ? body.packs : [];
            // A catalogue that changed between two pages can repeat a pack.
            const known = new Set(packs.value.map((pack) => pack.project));

            packs.value = next
                ? [
                      ...packs.value,
                      ...found.filter((pack) => !known.has(pack.project)),
                  ]
                : found;
            // A list that starts over is read from its top, or its end would ask for the next page at once.
            if (!next) {
                await nextTick();
                shown.value?.scrollTo(0, 0);
            }

            more.value = found.length >= PAGE;
            message.value = response.ok ? '' : body.message;
        }
    } catch {
        if (current === latestSearch) {
            if (!next) {
                packs.value = [];
            }

            more.value = false;
            message.value = t('The modpack list could not be loaded.');
        }
    } finally {
        if (current === latestSearch) {
            loading.value = false;
        }
    }
};

let debounce: ReturnType<typeof setTimeout>;

watch(query, () => {
    clearTimeout(debounce);
    debounce = setTimeout(load, 300);
});

watch(sort, () => void load());

// The next page loads when the end of the list scrolls into view.
const end = ref<HTMLElement | null>(null);
const shown = ref<HTMLElement | null>(null);
const nearEnd = new IntersectionObserver(([entry]) => {
    if (entry.isIntersecting && more.value && !loading.value) {
        void load(true);
    }
});

watch(end, (now, before) => {
    if (before) {
        nearEnd.unobserve(before);
    }

    if (now) {
        nearEnd.observe(now);
    }
});

onBeforeUnmount(() => nearEnd.disconnect());

watch(
    platform,
    (now, before) => {
        if (before) {
            picked.value = null;
            link.value = '';
        }

        void load();
    },
    { immediate: true },
);

// A pasted link is picked at once under its own text, and gets the pack's name and picture when Modrinth knows it.
watch(link, async (typed) => {
    const url = typed.trim();

    if (!url) {
        return;
    }

    picked.value = { project: url, name: url, icon: null };

    try {
        const response = await fetch(lookup.url({ query: { link: url } }), {
            headers: { Accept: 'application/json' },
        });

        if (response.ok && picked.value?.project === url) {
            picked.value = { project: url, ...(await response.json()) };
        }
    } catch {
        // The server looks it up again when the form is saved.
    }
});

const pick = (pack: Pack) => {
    picked.value = { project: pack.project, name: pack.name, icon: pack.icon };
    link.value = '';
};

// A pasted link already names its version.
const versions = ref<{ id: string; name: string }[]>([]);
const version = ref(props.initial?.version ?? '');

watch(
    () => picked.value?.project,
    async (project, before) => {
        if (before !== undefined) {
            version.value = '';
        }
        versions.value = [];

        if (!project || project.startsWith('https://')) {
            return;
        }

        try {
            const response = await fetch(
                versionsRoute.url({
                    query: { platform: platform.value, project },
                }),
                { headers: { Accept: 'application/json' } },
            );

            if (response.ok && picked.value?.project === project) {
                versions.value = (await response.json()).versions;
            }
        } catch {
            // Without the list the newest version is installed, which is the default anyway.
        }
    },
    { immediate: true },
);

const compact = new Intl.NumberFormat(undefined, { notation: 'compact' });
</script>

<template>
    <div class="flex flex-col gap-3">
        <input type="hidden" name="modpack_project" :value="picked?.project" />
        <input type="hidden" name="modpack_name" :value="picked?.name" />
        <input type="hidden" name="modpack_icon" :value="picked?.icon" />
        <input
            type="hidden"
            name="modpack_version_name"
            :value="versions.find((entry) => entry.id === version)?.name"
        />
        <input type="hidden" name="mc_version" value="LATEST" />

        <div
            role="radiogroup"
            :aria-label="t('Modpack source')"
            class="-mb-px flex flex-wrap gap-1 border-b border-border"
        >
            <label
                v-for="option in platforms"
                :key="option.value"
                class="cursor-pointer border-b-2 border-transparent px-3 py-2 text-[0.9375rem] text-muted-foreground has-checked:border-primary has-checked:font-semibold has-checked:text-primary has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
            >
                <input
                    v-model="platform"
                    type="radio"
                    :value="option.value"
                    class="sr-only"
                />
                {{ option.label }}
            </label>
        </div>

        <p
            v-if="platform === 'AUTO_CURSEFORGE' && !curseforge"
            class="text-sm text-muted-foreground"
        >
            {{
                t(
                    "CurseForge needs an API key. Set CURSEFORGE_API_KEY in the panel's environment, then reload this page.",
                )
            }}
        </p>

        <template v-else>
            <div class="flex flex-wrap gap-2">
                <div class="min-w-48 flex-1">
                    <Label for="pack_search" class="sr-only">{{
                        t('Search modpacks')
                    }}</Label>
                    <Input
                        id="pack_search"
                        v-model="query"
                        type="search"
                        :placeholder="
                            t('Search :platform', { platform: platformLabel })
                        "
                    />
                </div>
                <!-- FTB's list has no order to choose. -->
                <div v-if="platform !== 'FTBA'">
                    <Label for="pack_sort" class="sr-only">{{
                        t('Sort by')
                    }}</Label>
                    <select
                        id="pack_sort"
                        v-model="sort"
                        class="h-9 rounded-md border border-input bg-card px-2.5 text-sm"
                    >
                        <option
                            v-for="option in sorts"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{
                                t('Sort by: :order', { order: t(option.label) })
                            }}
                        </option>
                    </select>
                </div>
            </div>

            <p role="status" class="text-sm text-muted-foreground">
                {{
                    loading
                        ? t('Searching…')
                        : message ||
                          (packs.length ? '' : t('No packs match that search.'))
                }}
            </p>

            <div
                ref="shown"
                role="radiogroup"
                :aria-label="t('Modpack')"
                class="flex max-h-96 flex-col gap-2 overflow-y-auto pr-1"
            >
                <label
                    v-for="pack in packs"
                    :key="pack.project"
                    class="flex cursor-pointer items-center gap-3 rounded-md border border-input px-3 py-2 has-checked:border-primary has-checked:bg-muted has-focus-visible:ring-[3px] has-focus-visible:ring-ring/50"
                >
                    <input
                        type="radio"
                        :checked="picked?.project === pack.project"
                        class="size-4 accent-primary"
                        @change="pick(pack)"
                    />
                    <img
                        v-if="pack.icon"
                        :src="pack.icon"
                        alt=""
                        width="36"
                        height="36"
                        loading="lazy"
                        class="size-9 rounded-sm"
                    />
                    <span class="min-w-0 flex-1">
                        <span class="block font-semibold text-primary">{{
                            pack.name
                        }}</span>
                        <span
                            class="block truncate text-[0.8125rem] text-muted-foreground"
                            >{{ pack.description }}</span
                        >
                    </span>
                    <span
                        class="text-[0.8125rem] text-muted-foreground tabular-nums"
                        >{{
                            t(':count downloads', {
                                count: compact.format(pack.downloads),
                            })
                        }}</span
                    >
                    <PageLink
                        v-if="pageOf(pack.project)"
                        :href="pageOf(pack.project)!"
                        :name="pack.name"
                        :site="platformLabel"
                    />
                </label>
                <div v-if="more" ref="end" class="h-px shrink-0"></div>
            </div>

            <div v-if="platform === 'MODRINTH'" class="grid gap-2">
                <Label for="pack_link">{{
                    t('Or paste a Modrinth project or version link')
                }}</Label>
                <Input
                    id="pack_link"
                    v-model="link"
                    type="url"
                    placeholder="https://modrinth.com/modpack/…"
                />
            </div>

            <p
                v-if="platform === 'AUTO_CURSEFORGE'"
                class="text-[0.8125rem] text-muted-foreground"
            >
                {{
                    t(
                        'Some CurseForge packs block third-party downloads. If one does, the console says which files to fetch, and you upload them in Files.',
                    )
                }}
            </p>
        </template>

        <div v-if="picked && versions.length" class="grid gap-2">
            <Label for="modpack_version">{{ t('Pack version') }}</Label>
            <select
                id="modpack_version"
                v-model="version"
                name="modpack_version"
                class="h-9 w-full rounded-md border border-input bg-card px-2.5 text-sm"
            >
                <option value="">{{ t('Newest') }}</option>
                <option
                    v-for="entry in versions"
                    :key="entry.id"
                    :value="entry.id"
                >
                    {{ entry.name }}
                </option>
            </select>
        </div>

        <p v-if="picked" class="flex items-center gap-2 text-sm">
            <span class="text-muted-foreground">{{ t('Selected:') }}</span>
            <img
                v-if="picked.icon"
                :src="picked.icon"
                alt=""
                width="24"
                height="24"
                class="size-6 rounded-sm"
            />
            <span class="min-w-0 font-semibold break-all text-primary">{{
                picked.name
            }}</span>
        </p>
        <InputError :message="error" />
    </div>
</template>
