<script setup lang="ts">
import { Eye, EyeOff } from '@lucide/vue';
import { ref } from 'vue';
import { Input } from '@/components/ui/input';

defineOptions({ inheritAttrs: false });

const model = defineModel<string>();
const shown = ref(false);
</script>

<template>
    <div class="relative">
        <Input
            v-model="model"
            :type="shown ? 'text' : 'password'"
            class="pr-11"
            v-bind="$attrs"
        />
        <button
            type="button"
            class="absolute inset-y-0 right-0 flex w-10 items-center justify-center rounded-r-md text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
            :aria-label="
                shown ? 'Masquer le mot de passe' : 'Afficher le mot de passe'
            "
            :aria-pressed="shown"
            @click="shown = !shown"
        >
            <EyeOff v-if="shown" class="size-4" /><Eye v-else class="size-4" />
        </button>
    </div>
</template>
