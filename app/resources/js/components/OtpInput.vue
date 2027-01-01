<script setup lang="ts">
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';

const model = defineModel<string>({ required: true });
defineProps<{ disabled?: boolean }>();
</script>

<template>
    <InputOTP
        v-model="model"
        :maxlength="6"
        :disabled="disabled"
        autofocus
        inputmode="numeric"
        autocomplete="one-time-code"
        aria-label="Code à six chiffres"
    >
        <InputOTPGroup>
            <InputOTPSlot v-for="i in 6" :key="i" :index="i - 1" />
        </InputOTPGroup>
    </InputOTP>
</template>
