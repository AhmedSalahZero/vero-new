<template>
  <div ref="root" @focusout="leaveBox" @keydown.tab.capture="calendarIsOpen = false">
    <VueDatePicker
      :key="version"
      :model-value="modelValue"
      month-picker
      auto-apply
      teleport="body"
      format="MMM-yyyy"
      :text-input="{ format: readMonth }"
      :start-date="startDate"
      @open="calendarOpened"
      @closed="calendarClosed"
      @update:model-value="pick" />
  </div>
</template>

<script setup>
import { VueDatePicker } from '@vuepic/vue-datepicker'
import { ref } from 'vue'
import { readMonth } from '../../composables/readMonth'

defineProps({
  modelValue: { type: Object, default: null },
  startDate: { type: Date, default: null },
})
const emit = defineEmits(['update:modelValue'])
const root = ref(null)
const version = ref(0)
let calendarIsOpen = false
let openedAt = 0

const box = () => root.value?.querySelector('.dp__input')

// an emptied box sends January 1970
const pick = (month) => emit('update:modelValue', month?.year === 1970 ? null : month)

const calendarOpened = () => {
  calendarIsOpen = true
  openedAt = Date.now()
}

// a calendar that opens above its box takes the focus when it opens, and the typed text went nowhere
const leaveBox = ({ target, relatedTarget }) => {
  if (Date.now() - openedAt < 300 && relatedTarget?.closest('.dp__menu')) {
    setTimeout(() => target.focus({ preventScroll: true }))
    return
  }
  showSavedMonth()
}

const calendarClosed = () => {
  calendarIsOpen = false
  showSavedMonth()
}

// a text that is not a month was not taken: show the month that stays, not the text.
// Not while the calendar is open, the user may be choosing the month from it
const showSavedMonth = () => {
  setTimeout(() => {
    const text = box()?.value
    if (text && !calendarIsOpen && document.activeElement !== box() && !readMonth(text)) {
      version.value++
    }
  })
}
</script>
