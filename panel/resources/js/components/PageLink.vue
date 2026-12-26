<script setup lang="ts">
import { ExternalLink } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';

defineProps<{ href: string; name: string; site: string }>();
</script>

<template>
    <Button
        as="a"
        :href="href"
        target="_blank"
        rel="noopener noreferrer"
        variant="ghost"
        size="icon"
        :aria-label="t('Open the page of :name on :site', { name, site })"
        :title="t('Open the page of :name on :site', { name, site })"
    >
        <ExternalLink aria-hidden="true" />
    </Button>
</template>
