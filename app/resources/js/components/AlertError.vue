<script setup lang="ts">
import Notice from '@/components/Notice.vue';

defineProps<{ errors: string[] }>();
</script>

<template>
    <Notice tone="danger">
        <p v-for="error in new Set(errors)" :key="error">{{ error }}</p>
    </Notice>
</template>
