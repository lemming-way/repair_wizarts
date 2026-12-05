/** Упрощённая реализация sprintf */

type FormatValue = string | number | boolean | null | undefined;

function padNumber(numStr: string, width: number, fillChar: "0" | " "): string {
  if (width <= 0) return numStr;

  const isNegative = numStr.startsWith("-");
  const body = isNegative ? numStr.slice(1) : numStr;

  // При заполнении нулями знак '-' остаётся первым символом
  if (fillChar === "0" && isNegative) {
    return "-" + body.padStart(Math.max(0, width - 1), "0");
  }

  return numStr.padStart(width, fillChar);
}

export function sprintf(template: string, ...args: FormatValue[]): string {
  let argIndex = 0;

  return template.replace(
    /%(0?)(\d*)(s|d|(?:\.(\d+))?f)/g,
    (
      match: string,
      zeroPad: string,
      widthStr: string,
      spec: string,
      precisionStr?: string
    ): string => {
      if (argIndex >= args.length) return match;
      const val = args[argIndex++];

      if (spec === "s") {
        return String(val);
      }

      const width = widthStr ? Number(widthStr) : 0;
      const fillChar: "0" | " " = zeroPad === "0" ? "0" : " ";
      const num = Number(val);

      if (Number.isNaN(num)) {
        return "NaN";
      }

      if (spec === "d") {
        const rounded = String(Math.round(num));
        return padNumber(rounded, width, fillChar);
      }

      if (spec.endsWith("f")) {
        const digits = precisionStr !== undefined ? Number(precisionStr) : 6;
        const fixed = num.toFixed(digits);
        return padNumber(fixed, width, fillChar);
      }

      return match;
    }
  );
}
