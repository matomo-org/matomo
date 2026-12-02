/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

vi.mock('CoreHome', () => ({
  DateRangePicker: {},
  ExpandOnClick: {},
  PeriodDatePicker: {},
  Periods: {},
  format: (date: Date) => date.toISOString().substring(0, 10),
  parseDate: (date: string) => new Date(`${date}T00:00:00Z`),
  translate: (key: string, ...args: unknown[]) => (args.length ? `${key}|${args.join(',')}` : key),
  ucfirst: (text: string) => text,
}));

import EmbedPeriodSelector from './EmbedPeriodSelector.vue';

interface SelectorContext {
  maxRangeDays: number;
  rangeError: string;
  emitChange: ReturnType<typeof vi.fn>;
  exceedsMaxRange: (start: Date, end: Date) => boolean;
}

const { methods } = EmbedPeriodSelector as unknown as {
  methods: {
    selectRange: (this: SelectorContext, start: string, end: string) => void;
    exceedsMaxRange: (this: SelectorContext, start: Date, end: Date) => boolean;
  };
};

function context(maxRangeDays: number): SelectorContext {
  const ctx = { maxRangeDays, rangeError: '', emitChange: vi.fn() } as unknown as SelectorContext;
  ctx.exceedsMaxRange = methods.exceedsMaxRange.bind(ctx);
  return ctx;
}

describe('Comments/EmbedPeriodSelector range cap', () => {
  it('applies a range of exactly the maximum length', () => {
    const ctx = context(366);
    methods.selectRange.call(ctx, '2024-01-01', '2024-12-31');

    expect(ctx.emitChange).toHaveBeenCalledTimes(1);
    expect(ctx.rangeError).toBe('');
  });

  it('refuses a longer range and explains why', () => {
    const ctx = context(366);
    methods.selectRange.call(ctx, '2024-01-01', '2025-01-01');

    expect(ctx.emitChange).not.toHaveBeenCalled();
    expect(ctx.rangeError).toBe('Comments_ErrorEmbedRangeTooLong|366');
  });

  it('has no limit without a maximum', () => {
    const ctx = context(0);
    methods.selectRange.call(ctx, '2020-01-01', '2025-12-31');

    expect(ctx.emitChange).toHaveBeenCalledTimes(1);
  });
});
