<script setup lang="ts">
defineProps<{ message?: string }>();
</script>

<template>
    <p v-if="message" role="alert" class="text-xs font-medium text-danger">
        {{ message }}
    </p>
</template>
