<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  SPEC 8.24.12 (RM-363): which identity provider, if any, may connect AI
  applications for an organisation's people without asking each of them.

  🛑 Changing one that is set ends every connection it made, so that asks
  first. Choosing the first one ends nothing, and does not.
-->
<script setup>
import { useForm } from '@inertiajs/vue3'
import { computed } from 'vue'
import ConfirmButton from '@/Components/ConfirmButton.vue'
import LabelledField from '@/Components/LabelledField.vue'
import PageNotice from '@/Components/PageNotice.vue'
import PagePanel from '@/Components/PagePanel.vue'
import { Button } from '@/Components/ui/button'
import { NativeSelect } from '@/Components/ui/native-select'

const props = defineProps({
  base: { type: String, required: true },
  // { binding_id, active, choices: [{ id, name, issuer }], audience, resource, scope }
  provider: { type: Object, required: true },
  t: { type: Object, required: true },
})

const form = useForm({ binding_id: props.provider.binding_id ?? '' })
const changed = computed(() => (form.binding_id || null) !== props.provider.binding_id)
// One that is set but no longer offered still has to be shown as what is set.
const missing = computed(
  () =>
    props.provider.binding_id !== null &&
    !props.provider.choices.some((choice) => choice.id === props.provider.binding_id),
)

const save = () =>
  form
    .transform((data) => ({ binding_id: data.binding_id || null }))
    .put(`${props.base}/identity-provider`, { preserveScroll: true })
</script>

<template>
  <PagePanel :title="t.idp_title" data-testid="agent-identity-provider">
    <template #intro>{{ t.idp_intro }}</template>

    <PageNotice
      v-if="provider.binding_id !== null && !provider.active"
      tone="warning"
      role="note"
      class="mb-5"
      data-testid="idp-inactive"
      >{{ t.idp_inactive }}</PageNotice
    >

    <p
      v-if="provider.choices.length === 0 && provider.binding_id === null"
      class="text-muted-foreground text-sm"
      data-testid="idp-empty"
    >
      {{ t.idp_empty }}
    </p>

    <form v-else class="flex max-w-xl flex-col gap-5" @submit.prevent="save">
      <LabelledField
        v-slot="{ field }"
        :label="t.idp_label"
        :help="t.idp_help"
        :error="form.errors.binding_id"
      >
        <NativeSelect v-bind="field" v-model="form.binding_id" name="binding_id">
          <option value="">{{ t.idp_none }}</option>
          <option v-if="missing" :value="provider.binding_id" disabled>
            {{ t.idp_unavailable }}
          </option>
          <option v-for="choice in provider.choices" :key="choice.id" :value="choice.id">
            {{ choice.issuer ? `${choice.name} (${choice.issuer})` : choice.name }}
          </option>
        </NativeSelect>
      </LabelledField>

      <div>
        <ConfirmButton
          v-if="provider.binding_id !== null && changed"
          :label="t.save"
          :question="t.idp_change_question"
          :cancel="t.cancel"
          variant="default"
          size="default"
          :disabled="form.processing"
          @confirm="save"
        />
        <Button v-else type="submit" :disabled="form.processing || !changed">{{ t.save }}</Button>
      </div>

      <div v-if="provider.binding_id !== null" class="border-t pt-5" data-testid="idp-details">
        <h3 class="mb-3 text-sm font-medium">{{ t.idp_details }}</h3>
        <dl class="grid gap-3 text-sm">
          <div v-for="item in ['audience', 'resource', 'scope']" :key="item">
            <dt class="text-muted-foreground">{{ t[`idp_${item}`] }}</dt>
            <dd class="font-mono break-all">{{ provider[item] }}</dd>
          </div>
        </dl>
      </div>
    </form>
  </PagePanel>
</template>
