import { ref } from 'vue'

// the number an untouched box sends back when the user leaves it: its value rounded as InputNumber shows it
const shownNumber = (value, digits) => {
  if (value === null || value === undefined || value === '') {
    return null
  }
  const format = new Intl.NumberFormat('en-US', { useGrouping: false, maximumFractionDigits: digits })
  return Number(format.format(value))
}

// Leaving a number box sends its rounded value back even when nothing was typed: 33.33333321904762 became 33.333, and
// three such rows no longer made 100%. So a box is saved only when the user typed in it, or when it sends another
// number than the one it showed (the arrow and Home keys). InputNumber reports only a typed number that differs from the
// one on the screen, so the cell around the boxes also listens for pasted text and for phone keyboards.
export function useTypedBoxes() {
  let typed = false
  let boxToRedraw = null
  let textBeforePaste = null
  const boxVersions = ref({})

  const markTyped = () => {
    typed = true
  }

  // InputNumber refuses a text like 33.33% and leaves the box as it was, so nothing was typed
  const beforePaste = (event) => {
    textBeforePaste = event.target.value
  }
  const afterPaste = (event) => {
    if (event.target.value !== textBeforePaste) {
      markTyped()
    }
  }

  const isChanged = (newValue, savedValue, digits) => {
    const result = typed || newValue !== shownNumber(savedValue, digits)
    typed = false
    return result
  }

  // a box keeps showing what was typed when its value did not change (an amount above the projection)
  const redrawIfDifferent = (box, newValue, savedValue) => {
    boxToRedraw = newValue !== shownNumber(savedValue, 0) ? box : null
  }

  // drawing it again before the focus moved would lose the place, and Tab would not reach the next box
  const leaveBox = (box) => {
    setTimeout(() => {
      if (boxToRedraw === box) {
        boxToRedraw = null
        boxVersions.value[box] = (boxVersions.value[box] ?? 0) + 1
      }
    })
  }

  return { boxVersions, markTyped, beforePaste, afterPaste, isChanged, redrawIfDifferent, leaveBox }
}
