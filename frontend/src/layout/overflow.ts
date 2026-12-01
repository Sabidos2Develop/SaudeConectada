/**
 * Quantas abas cabem, em ordem, na largura disponível.
 *
 * Se todas couberem, o botão "Mais" não aparece e não ocupa espaço. Se alguma ficar de
 * fora, o espaço do botão "Mais" é reservado antes de contar as que cabem.
 */
export function countVisibleTabs(tabWidths: readonly number[], moreWidth: number, gap: number, available: number): number {
  const total = tabWidths.reduce((sum, width) => sum + width, 0) + gap * Math.max(tabWidths.length - 1, 0)
  if (total <= available) return tabWidths.length

  let used = moreWidth
  let count = 0
  for (const width of tabWidths) {
    if (used + gap + width > available) break
    used += gap + width
    count++
  }
  return count
}
