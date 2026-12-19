<!--
  SPDX-FileCopyrightText: 2026 The DocUp contributors
  SPDX-License-Identifier: Apache-2.0

  What each role that can be given in an organisation lets a person do, in
  plain words (RM-342). Only the roles the page offers are listed, so the
  help never describes a role nobody here can be given; the organisation's
  roles first, then the ones that apply to one project.
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  // The page's `roles`: `{ value, project }`, as MembersController sends them.
  roles: { type: Array, required: true },
  // The page's `t` (dashboard.members).
  t: { type: Object, required: true },
})

const groups = computed(() =>
  [
    { key: 'organisation', heading: props.t.role_help.organisation, project: false },
    { key: 'project', heading: props.t.role_help.project, project: true },
  ]
    .map((group) => ({
      ...group,
      roles: props.roles.filter((role) => role.project === group.project),
    }))
    .filter((group) => group.roles.length > 0),
)
</script>

<template>
  <div class="flex flex-col gap-5" data-role-definitions>
    <section v-for="group in groups" :key="group.key">
      <h3 class="mb-2 text-sm font-semibold">{{ group.heading }}</h3>
      <dl class="flex flex-col gap-3">
        <div v-for="role in group.roles" :key="role.value" :data-role-definition="role.value">
          <dt class="font-medium">{{ t.roles?.[role.value] ?? role.value }}</dt>
          <dd class="text-muted-foreground text-sm">{{ t.role_help.describe?.[role.value] }}</dd>
        </div>
      </dl>
    </section>
  </div>
</template>
