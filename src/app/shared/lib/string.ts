const HAS_MODERN_UNICODE = (() => {
  if (typeof window.Intl?.Segmenter !== 'function') {
    return false;
  }
  try {
    new RegExp('\\p{L}\\p{N}', 'u');
    return true;
  } catch {
    return false;
  }
})();

const graphemeSegmenter = HAS_MODERN_UNICODE
  ? new Intl.Segmenter(undefined, { granularity: 'grapheme' })
  : null;

export function cutString(value: string, length: number) {
  if (length <= 0 || !value) return '';

  const iterator: Iterator<{ segment?: string } | string> = graphemeSegmenter
    ? graphemeSegmenter.segment(value)[Symbol.iterator]()
    : value[Symbol.iterator]();

  let result = '';
  for (let i = 0; i < length; i++) {
    const step = iterator.next();
    if (step.done) break;

    const unit = typeof step.value === 'string' ? step.value : step.value.segment;
    if (unit) result += unit;
  }

  return result;
}

export function getInitials(name: string) {
  if (!name) return '?';
  const normalized = name.normalize('NFC').trim();
  if (!normalized) return '?';

  let words: string[];

  if (HAS_MODERN_UNICODE) {
    const re = /(?:^|\s+)[\S]*?([\p{L}\p{N}]+)/gu;
    words = [];
    const word1 = re.exec(normalized)?.[1];
    if (word1) {
      words.push(word1);
      const word2 = re.exec(normalized)?.[1];
      if (word2) words.push(word2);
    }
  } else {
    words = normalized.split(/\s+/, 2).filter(Boolean);
  }

  if (words.length === 0) return '?';

  if (words.length === 1) {
    return cutString(words[0], 2);
  }

  return words.map((word) => cutString(word, 1)).join('');
}

export function countUnicodeChars(value: string) {
  const iterable = graphemeSegmenter
    ? graphemeSegmenter.segment(value)
    : value;
  let count = 0;
  // eslint-disable-next-line @typescript-eslint/no-unused-vars
  for (const _ of iterable) count++;
  return count;
}
