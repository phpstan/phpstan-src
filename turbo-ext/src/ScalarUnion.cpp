/*
 * PHPStanTurbo\ScalarUnion — native implementation of
 * PHPStan\Type\ScalarUnion.
 *
 * Declared as PHPStan\Type\ScalarUnion itself at activation: final, static
 * methods only. The numbers are swept as the twin sweeps them: integer
 * intervals with null for an unbounded side, float intervals with their
 * infinities, merged in the order of their lower bounds, the member index
 * breaking ties. The integer bounds of intersectIntegers()
 * and removeIntegers() are the twin's int|float: an integer or an infinity.
 *
 * The private helpers are inlined into the public bodies, as the twin's
 * callables of mergeIntervals() are into its two instantiations.
 */

#include "UnionRules.h"
#include "Engine.h"
#include "generated/ScalarUnion.h"

#include <algorithm>
#include <cmath>
#include <cstdint>
#include <cstring>
#include <unordered_set>

namespace sigs = ptdecl::ScalarUnion::sig;

zend_class_entry *pt_ce_scalar_union = nullptr;

/* {{{ the PHP collaborators: StringRefinement is not shadowed */

static pt_method_site pt_scalar_union_of_constant_site;
static pt_method_site pt_scalar_union_to_type_site;

/* StringRefinement::ofConstant($string); -1 = pending exception */
static zend_long stringRefinementOfConstant(zval *string)
{
	zv::Val cells = pt_call_static_cached(pt_scalar_union_of_constant_site, PT_CLASS_STRING_REFINEMENT, PT_LC("ofconstant"), 1, string);
	if (UNEXPECTED(cells.isUndef())) return -1;
	return zval_get_long(cells.raw());
}

/* StringRefinement::toType($cells): a Type or null */
static zv::Val stringRefinementToType(zend_long cells)
{
	zval argv[1];
	ZVAL_LONG(&argv[0], cells);
	return pt_call_static_cached(pt_scalar_union_to_type_site, PT_CLASS_STRING_REFINEMENT, PT_LC("totype"), 1, argv);
}

/* }}} */

namespace phpstanturbo {

/* Mirrors PHPStan\Type\ScalarUnion. */
class ScalarUnion
{
public:
	/* unionNumbers(list<array{Type, NumberSet}> $members): array{list<Type>, list<Type>} */
	static zv::Val unionNumbers(zval *members)
	{
		std::vector<pt_number_member> parsed;
		for (zv::ArrayEntry entry : zv::ArrRef(members)) {
			zval *pair = entry.value().deref().raw();
			zval *type = Z_TYPE_P(pair) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(pair), 0) : NULL;
			zval *numbers = Z_TYPE_P(pair) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(pair), 1) : NULL;
			if (UNEXPECTED(type == NULL || numbers == NULL || Z_TYPE_P(type) != IS_OBJECT || Z_TYPE_P(numbers) != IS_OBJECT)) {
				zend_type_error("phpstan_turbo: ScalarUnion::unionNumbers() expects a list of array{Type, NumberSet}");
				return zv::Val();
			}
			parsed.push_back({ type, {} });
			if (UNEXPECTED(!pt_number_set_read(Z_OBJ_P(numbers), parsed.back().numbers))) return zv::Val();
		}

		std::vector<zv::Val> ranges;
		std::vector<zval *> constants;
		if (UNEXPECTED(!unionNumbersOf(parsed, ranges, constants))) return zv::Val();

		zv::Arr rangeList = zv::Arr::create((uint32_t) ranges.size());
		for (zv::Val &range : ranges) {
			rangeList.push(std::move(range));
		}
		zv::Arr constantList = zv::Arr::create((uint32_t) constants.size());
		for (zval *constant : constants) {
			constantList.push(zv::Ref(constant));
		}
		zv::Arr result = zv::Arr::create(2);
		result.push(std::move(rangeList));
		result.push(std::move(constantList));
		return zv::Val(std::move(result));
	}

	/* the body of unionNumbers(): the ranges (owned), then the constants
	 * left (the members' types, borrowed); false = pending exception */
	[[nodiscard]] static bool unionNumbersOf(const std::vector<pt_number_member> &members, std::vector<zv::Val> &ranges, std::vector<zval *> &constantsOut)
	{
		std::vector<Interval<NullableLong>> integers;
		std::vector<Interval<FloatBound>> floats;
		/* the members holding NAN alone, by index */
		std::vector<std::pair<size_t, zval *>> nans;
		bool nanAbsorbed = false;
		for (size_t index = 0; index < members.size(); index++) {
			zval *type = members[index].type;
			const NumberSetData &set = members[index].numbers;
			for (const NumberSetData::IntegerInterval &interval : set.integerIntervals) {
				integers.push_back({ interval.min, interval.max, type, index });
			}
			for (const NumberSetData::FloatInterval &interval : set.floatIntervals) {
				floats.push_back({ { interval.min }, { interval.max }, type, index });
			}
			if (set.nan) {
				if (set.floatIntervals.empty()) {
					nans.emplace_back(index, type);
				} else {
					/* float holds NAN next to its range */
					nanAbsorbed = true;
				}
			}
		}

		Merged integerMerged;
		if (UNEXPECTED(!mergeIntervals(integers, integerMerged))) return false;
		Merged floatMerged;
		if (UNEXPECTED(!mergeIntervals(floats, floatMerged))) return false;

		for (zv::Val &range : integerMerged.ranges) {
			ranges.push_back(std::move(range));
		}
		for (zv::Val &floatRange : floatMerged.ranges) {
			/* float<-INF, INF> and NAN make float */
			if (!nans.empty() || nanAbsorbed) {
				zv::Val numbers = unionrules::exactNumberSet(floatRange.raw());
				if (UNEXPECTED(numbers.isUndef())) return false;
				if (Z_TYPE_P(numbers.raw()) == IS_OBJECT) {
					NumberSetData set;
					if (UNEXPECTED(!pt_number_set_read(Z_OBJ_P(numbers.raw()), set))) return false;
					if (set.floatIntervals.size() == 1 && set.floatIntervals[0].min == -HUGE_VAL && set.floatIntervals[0].max == HUGE_VAL) {
						if (!set.nan) {
							zval floatType;
							if (UNEXPECTED(!pt_float_type_new(&floatType))) return false;
							floatRange = zv::Val::adopt(floatType);
						}
						nans.clear();
					}
				}
			}
			ranges.push_back(std::move(floatRange));
		}

		/* $integerConstants + $floatConstants, the first NAN, ksort() */
		std::vector<std::pair<size_t, zval *>> constants = integerMerged.constants;
		for (const auto &constant : floatMerged.constants) {
			if (!hasIndex(constants, constant.first)) constants.push_back(constant);
		}
		if (!nanAbsorbed && !nans.empty()) {
			bool replaced = false;
			for (auto &constant : constants) {
				if (constant.first == nans[0].first) {
					constant.second = nans[0].second;
					replaced = true;
				}
			}
			if (!replaced) constants.push_back(nans[0]);
		}
		std::stable_sort(constants.begin(), constants.end(), [](const auto &a, const auto &b) { return a.first < b.first; });
		for (const auto &constant : constants) {
			constantsOut.push_back(constant.second);
		}
		return true;
	}

	/* intersectIntegers(non-empty-list<list<Type>> $operands): ?list<Type> */
	static zv::Val intersectIntegers(zval *operands)
	{
		std::vector<Bounds> intervals;
		bool first = true;
		for (zv::ArrayEntry entry : zv::ArrRef(operands)) {
			zval *members = entry.value().deref().raw();
			if (UNEXPECTED(Z_TYPE_P(members) != IS_ARRAY)) {
				zend_type_error("phpstan_turbo: ScalarUnion::intersectIntegers() expects a list of lists of %s", ptcls::type);
				return zv::Val();
			}
			std::vector<Bounds> operandIntervals;
			bool exact = false;
			if (UNEXPECTED(!getIntegerIntervals(members, operandIntervals, exact))) return zv::Val();
			if (!exact) return zv::Val::null();
			intervals = first ? std::move(operandIntervals) : intersectIntervals(intervals, operandIntervals);
			first = false;
		}

		return createIntegers(intervals);
	}

	/* removeIntegers(list<Type> $members, list<Type> $membersToRemove): ?list<Type> */
	static zv::Val removeIntegers(zval *members, zval *membersToRemove)
	{
		std::vector<Bounds> intervals;
		bool exact = false;
		if (UNEXPECTED(!getIntegerIntervals(members, intervals, exact))) return zv::Val();
		if (!exact) return zv::Val::null();
		std::vector<Bounds> intervalsToRemove;
		if (UNEXPECTED(!getIntegerIntervals(membersToRemove, intervalsToRemove, exact))) return zv::Val();
		if (!exact) return zv::Val::null();

		std::vector<Bounds> result;
		size_t j = 0;
		size_t removeCount = intervalsToRemove.size();
		for (const Bounds &interval : intervals) {
			Bound min = interval.min;
			Bound max = interval.max;
			while (j < removeCount && compare(intervalsToRemove[j].max, min) < 0) {
				j++;
			}
			/* the removed intervals from $j on overlap this one or come after it */
			for (size_t k = j; k < removeCount && compare(intervalsToRemove[k].min, max) <= 0; k++) {
				const Bounds &removed = intervalsToRemove[k];
				if (compare(removed.min, min) > 0) {
					result.push_back({ min, predecessor(removed.min) });
				}
				min = successor(removed.max);
			}
			if (compare(min, max) > 0) continue;
			result.push_back({ min, max });
		}

		return createIntegers(result);
	}

	/* unionStrings(list<Type> $refinements, list<Type> $constantStrings): array{list<Type>, list<Type>} */
	static zv::Val unionStrings(zval *refinements, zval *constantStrings)
	{
		/* cells, type, whether it is a constant; a merged-away item is UNDEF */
		std::vector<StringItem> items;
		for (zv::ArrayEntry entry : zv::ArrRef(refinements)) {
			zval *refinement = entry.value().deref().raw();
			if (UNEXPECTED(Z_TYPE_P(refinement) != IS_OBJECT)) return typeListError("unionStrings");
			zend_long cells;
			bool has;
			if (UNEXPECTED(!unionrules::stringRefinement(refinement, cells, has))) return zv::Val();
			items.push_back({ has ? cells : PT_STRING_CELLS_ALL, zv::Val::copyOf(zv::Ref(refinement)), false });
		}

		zend_long held = 0;
		for (const StringItem &item : items) {
			held |= item.cells;
		}

		zv::Arr constants = zv::Arr::create(0);
		for (zv::ArrayEntry entry : zv::ArrRef(constantStrings)) {
			zval *constant = entry.value().deref().raw();
			if (UNEXPECTED(Z_TYPE_P(constant) != IS_OBJECT)) return typeListError("unionStrings");
			zv::Val strings = pt_type_call(Z_OBJ_P(constant), PT_LC("getconstantstrings"), 0, NULL);
			if (UNEXPECTED(strings.isUndef())) return zv::Val();
			zval *string = Z_TYPE_P(strings.raw()) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(strings.raw()), 0) : NULL;
			if (UNEXPECTED(string == NULL || Z_TYPE_P(string) != IS_OBJECT)) {
				zend_type_error("phpstan_turbo: ScalarUnion::unionStrings() expects constant strings");
				return zv::Val();
			}
			zend_long cells = stringRefinementOfConstant(string);
			if (UNEXPECTED(cells < 0)) return zv::Val();
			if ((held & cells) == cells && isHeldByOne(items, cells)) continue;
			if (!items.empty() && isSingleStringValue(cells)) {
				items.push_back({ cells, zv::Val::copyOf(zv::Ref(constant)), true });
				continue;
			}
			constants.push(zv::Ref(constant));
		}

		size_t count = items.size();
		for (size_t i = 0; i < count; i++) {
			if (items[i].type.isUndef()) continue;
			for (size_t j = i + 1; j < count; j++) {
				if (items[j].type.isUndef()) continue;
				zend_long unionCells = items[i].cells | items[j].cells;
				if (unionCells == items[i].cells && !items[i].isConstant) {
					/* the member at $i takes the other in, and the members
					 * before $j were already paired with it */
					items[j].type.release();
					continue;
				}
				StringItem merged;
				if (unionCells == items[j].cells && !items[j].isConstant) {
					merged = std::move(items[j]);
				} else {
					zv::Val type = stringRefinementToType(unionCells);
					if (UNEXPECTED(type.isUndef())) return zv::Val();
					if (Z_TYPE_P(type.raw()) == IS_NULL && (items[i].isConstant || items[j].isConstant)) {
						/* the value of a constant is its value whether a string holding it is literal or not */
						unionCells = widenConstant(items[i]) | widenConstant(items[j]);
						type = stringRefinementToType(unionCells);
						if (UNEXPECTED(type.isUndef())) return zv::Val();
					}
					if (Z_TYPE_P(type.raw()) == IS_NULL) continue;
					merged = { unionCells, std::move(type), false };
				}

				items[i] = std::move(merged);
				items[j].type.release();
				/* the merged member may now merge with one before it; the
				 * loop's increment starts it over at 0 */
				i = (size_t) -1;
				break;
			}
		}

		zv::Arr result = zv::Arr::create((uint32_t) items.size());
		for (StringItem &item : items) {
			if (item.type.isUndef()) continue;
			if (item.isConstant) {
				constants.push(std::move(item.type));
				continue;
			}
			result.push(std::move(item.type));
		}

		zv::Arr pair = zv::Arr::create(2);
		pair.push(std::move(result));
		pair.push(std::move(constants));
		return zv::Val(std::move(pair));
	}

private:
	/* {{{ unionNumbers() */

	/* a bound of the floats, which are bounded by their infinities */
	struct FloatBound
	{
		static constexpr bool isNull = false;
		double value;
	};

	/* array{T, T, Type, int}: the bounds (NullableLong or FloatBound), the
	 * member, its index */
	template <typename T>
	struct Interval
	{
		T min;
		T max;
		zval *type;
		size_t index;
	};

	struct Merged
	{
		std::vector<zv::Val> ranges;
		/* the constants left, by member index */
		std::vector<std::pair<size_t, zval *>> constants;
	};

	template <typename T>
	static bool isConstant(const Interval<T> &item)
	{
		return !item.min.isNull && !item.max.isNull && item.min.value == item.max.value;
	}

	template <typename T>
	static bool sameBound(T a, T b)
	{
		return a.isNull == b.isNull && (a.isNull || a.value == b.value);
	}

	template <typename T>
	struct BoundsHash
	{
		size_t operator()(const std::pair<T, T> &bounds) const
		{
			auto part = [](T bound) { return bound.isNull ? (size_t) 0x9E3779B97F4A7C15ull : std::hash<decltype(bound.value)>()(bound.value); };
			return part(bounds.first) * 31 + part(bounds.second);
		}
	};

	template <typename T>
	struct BoundsEqual
	{
		bool operator()(const std::pair<T, T> &a, const std::pair<T, T> &b) const
		{
			return sameBound(a.first, b.first) && sameBound(a.second, b.second);
		}
	};

	/* compareBound(): orders the lower bounds, null being the smallest */
	template <typename T>
	static int compareBound(T a, T b)
	{
		if (a.isNull || b.isNull) {
			int left = a.isNull ? 0 : 1;
			int right = b.isNull ? 0 : 1;
			return (left > right) - (left < right);
		}
		return (a.value > b.value) - (a.value < b.value);
	}

	/* whether an interval starting at min meets one ending at max:
	 * `$max === null || $min === null || $min - 1 <= $max` */
	static bool touches(NullableLong max, NullableLong min)
	{
		if (max.isNull || min.isNull) return true;
		return min.value == ZEND_LONG_MIN || min.value - 1 <= max.value;
	}

	/* `$min <= $max || $min === FloatRangeType::next($max)` */
	static bool touches(FloatBound max, FloatBound min)
	{
		return min.value <= max.value || min.value == pt_float_range_next(max.value);
	}

	/* the key that keeps one of the constants of the same value: the integer,
	 * or the bits of the float constant's value (both zeros are one bound,
	 * but two constants); false = pending exception */
	[[nodiscard]] static bool constantKey(const Interval<NullableLong> &item, uint64_t &key)
	{
		key = (uint64_t) item.min.value;
		return true;
	}

	[[nodiscard]] static bool constantKey(const Interval<FloatBound> &item, uint64_t &key)
	{
		zv::Val values = pt_type_op(Z_OBJ_P(item.type), PT_OP_GET_CONSTANT_SCALAR_VALUES, 0, NULL);
		if (UNEXPECTED(values.isUndef())) return false;
		zval *value = Z_TYPE_P(values.raw()) == IS_ARRAY ? zend_hash_index_find(Z_ARRVAL_P(values.raw()), 0) : NULL;
		double d = value != NULL ? zval_get_double(value) : 0.0;
		memcpy(&key, &d, sizeof key);
		return true;
	}

	/* IntegerRangeType::fromInterval($min, $max) / FloatRangeType::fromInterval($min, $max) */
	static zv::Val create(NullableLong min, NullableLong max) { return pt_integer_range_from_interval(min, max, 0); }

	static zv::Val create(FloatBound min, FloatBound max) { return pt_float_range_from_interval(min.value, max.value); }

	/* mergeIntervals(): the ranges, then the constants left by member
	 * index; false = pending exception */
	template <typename T>
	[[nodiscard]] static bool mergeIntervals(std::vector<Interval<T>> &items, Merged &out)
	{
		if (items.empty()) return true;

		/* A range repeated adds nothing: sorted after the first one of its
		 * bounds, it never takes that one's place. A constant stays, both
		 * zeros being one bound but two constants. */
		{
			std::unordered_set<std::pair<T, T>, BoundsHash<T>, BoundsEqual<T>> seenBounds;
			std::vector<Interval<T>> kept;
			kept.reserve(items.size());
			for (const Interval<T> &item : items) {
				if (!isConstant(item) && !seenBounds.insert({ item.min, item.max }).second) continue;
				kept.push_back(item);
			}
			items = std::move(kept);
		}

		std::stable_sort(items.begin(), items.end(), [](const Interval<T> &a, const Interval<T> &b) {
			int bound = compareBound(a.min, b.min);
			if (bound != 0) return bound < 0;
			return a.index < b.index;
		});

		size_t groupStart = 0;
		T groupMax = items[0].max;
		for (size_t i = 0; i < items.size(); i++) {
			const Interval<T> &item = items[i];
			if (i > groupStart && !touches(groupMax, item.min)) {
				if (UNEXPECTED(!flush(items, groupStart, i, out))) return false;
				groupStart = i;
			}
			if (i == groupStart || (!groupMax.isNull && (item.max.isNull || item.max.value > groupMax.value))) {
				groupMax = item.max;
			}
		}
		return flush(items, groupStart, items.size(), out);
	}

	/* the $flush closure of mergeIntervals() over the group [start, end) */
	template <typename T>
	[[nodiscard]] static bool flush(const std::vector<Interval<T>> &items, size_t start, size_t end, Merged &out)
	{
		bool hasRange = false;
		for (size_t i = start; i < end; i++) {
			if (!isConstant(items[i])) {
				hasRange = true;
				break;
			}
		}

		if (!hasRange) {
			std::unordered_set<uint64_t> seen;
			for (size_t i = start; i < end; i++) {
				uint64_t key;
				if (UNEXPECTED(!constantKey(items[i], key))) return false;
				if (!seen.insert(key).second) continue;
				bool replaced = false;
				for (auto &constant : out.constants) {
					if (constant.first == items[i].index) {
						constant.second = items[i].type;
						replaced = true;
					}
				}
				if (!replaced) out.constants.emplace_back(items[i].index, items[i].type);
			}
			return true;
		}

		T min = items[start].min;
		T max = items[start].max;
		for (size_t i = start; i < end; i++) {
			const Interval<T> &item = items[i];
			if (!item.max.isNull && (max.isNull || item.max.value <= max.value)) continue;
			max = item.max;
		}

		/* a range that covers its group stays the same object */
		for (size_t i = start; i < end; i++) {
			const Interval<T> &item = items[i];
			if (isConstant(item)) continue;
			if (sameBound(item.min, min) && sameBound(item.max, max)) {
				out.ranges.push_back(zv::Val::copyOf(zv::Ref(item.type)));
				return true;
			}
		}
		zv::Val range = create(min, max);
		if (UNEXPECTED(range.isUndef())) return false;
		out.ranges.push_back(std::move(range));
		return true;
	}

	static bool hasIndex(const std::vector<std::pair<size_t, zval *>> &constants, size_t index)
	{
		for (const auto &constant : constants) {
			if (constant.first == index) return true;
		}
		return false;
	}

	/* }}} */

	/* {{{ intersectIntegers() and removeIntegers() */

	/* a bound of the twin's int|float: an integer, or -INF / INF */
	struct Bound
	{
		int infinity; /* -1 = -INF, 1 = INF, 0 = the integer */
		zend_long value;

		static Bound of(zend_long v) { return { 0, v }; }
		static Bound minusInfinity() { return { -1, 0 }; }
		static Bound plusInfinity() { return { 1, 0 }; }
	};

	struct Bounds
	{
		Bound min;
		Bound max;
	};

	/* `$a <=> $b` */
	static int compare(Bound a, Bound b)
	{
		if (a.infinity != 0 || b.infinity != 0) return (a.infinity > b.infinity) - (a.infinity < b.infinity);
		return (a.value > b.value) - (a.value < b.value);
	}

	/* the next integer, or INF after the biggest one */
	static Bound successor(Bound bound)
	{
		return bound.infinity == 0 && bound.value < ZEND_LONG_MAX ? Bound::of(bound.value + 1) : Bound::plusInfinity();
	}

	/* the previous integer, or -INF before the smallest one */
	static Bound predecessor(Bound bound)
	{
		return bound.infinity == 0 && bound.value > ZEND_LONG_MIN ? Bound::of(bound.value - 1) : Bound::minusInfinity();
	}

	/* getIntegerIntervals(): the integer intervals of the members, sorted
	 * and with the overlapping ones joined, exact = false for the twin's
	 * null; false = pending exception */
	[[nodiscard]] static bool getIntegerIntervals(zval *members, std::vector<Bounds> &out, bool &exact)
	{
		exact = false;
		std::vector<Bounds> intervals;
		for (zv::ArrayEntry entry : zv::ArrRef(members)) {
			zval *member = entry.value().deref().raw();
			if (UNEXPECTED(Z_TYPE_P(member) != IS_OBJECT)) {
				zend_type_error("phpstan_turbo: expected a list of %s, %s found", ptcls::type, zend_zval_value_name(member));
				return false;
			}
			zend_long kind = unionrules::kindMask(member);
			if (UNEXPECTED(kind < 0)) return false;
			if (kind != PT_KIND_INT) return true;
			zv::Val numbers = unionrules::exactNumberSet(member);
			if (UNEXPECTED(numbers.isUndef())) return false;
			if (Z_TYPE_P(numbers.raw()) != IS_OBJECT) return true;
			NumberSetData set;
			if (UNEXPECTED(!pt_number_set_read(Z_OBJ_P(numbers.raw()), set))) return false;
			for (const NumberSetData::IntegerInterval &interval : set.integerIntervals) {
				intervals.push_back({
					interval.min.isNull ? Bound::minusInfinity() : Bound::of(interval.min.value),
					interval.max.isNull ? Bound::plusInfinity() : Bound::of(interval.max.value),
				});
			}
		}

		out = coalesceIntervals(intervals);
		exact = true;
		return true;
	}

	/* the intervals sorted by their lower bounds, overlapping ones joined */
	static std::vector<Bounds> coalesceIntervals(std::vector<Bounds> &intervals)
	{
		std::stable_sort(intervals.begin(), intervals.end(), [](const Bounds &a, const Bounds &b) { return compare(a.min, b.min) < 0; });
		std::vector<Bounds> coalesced;
		for (const Bounds &interval : intervals) {
			if (!coalesced.empty() && compare(interval.min, coalesced.back().max) <= 0) {
				/* max() keeps the first of two equal bounds */
				if (compare(interval.max, coalesced.back().max) > 0) coalesced.back().max = interval.max;
				continue;
			}
			coalesced.push_back(interval);
		}
		return coalesced;
	}

	/* the intersection of two sorted, disjoint lists of intervals */
	static std::vector<Bounds> intersectIntervals(const std::vector<Bounds> &left, const std::vector<Bounds> &right)
	{
		std::vector<Bounds> intervals;
		size_t i = 0;
		size_t j = 0;
		while (i < left.size() && j < right.size()) {
			/* max() / min() keep the first of two equal bounds */
			Bound min = compare(right[j].min, left[i].min) > 0 ? right[j].min : left[i].min;
			Bound max = compare(right[j].max, left[i].max) < 0 ? right[j].max : left[i].max;
			if (compare(min, max) <= 0) {
				intervals.push_back({ min, max });
			}
			/* the interval ending first meets no later interval of the other side */
			if (compare(left[i].max, right[j].max) < 0) {
				i++;
			} else {
				j++;
			}
		}
		return intervals;
	}

	/* createIntegers(): the ranges and constants of the intervals */
	static zv::Val createIntegers(const std::vector<Bounds> &intervals)
	{
		zv::Arr types = zv::Arr::create((uint32_t) intervals.size());
		for (const Bounds &interval : intervals) {
			/* past either end of the integers, nothing is left of the interval */
			if (interval.min.infinity > 0 || interval.max.infinity < 0) continue;
			zv::Val type = pt_integer_range_from_interval(
				interval.min.infinity == 0 ? NullableLong::of(interval.min.value) : NullableLong::null(),
				interval.max.infinity == 0 ? NullableLong::of(interval.max.value) : NullableLong::null(),
				0
			);
			if (UNEXPECTED(type.isUndef())) return zv::Val();
			types.push(std::move(type));
		}
		return zv::Val(std::move(types));
	}

	/* }}} */

	/* {{{ unionStrings() */

	struct StringItem
	{
		zend_long cells;
		zv::Val type;
		bool isConstant;
	};

	/* StringRefinement::isSingleValue($cells) */
	static bool isSingleStringValue(zend_long cells)
	{
		return cells == PT_STRING_CELL_EMPTY || cells == PT_STRING_CELL_ZERO;
	}

	/* widenConstant(): the cells of a constant, literal or not */
	static zend_long widenConstant(const StringItem &item)
	{
		return item.isConstant ? pt_string_cells_of(item.cells) : item.cells;
	}

	static bool isHeldByOne(const std::vector<StringItem> &items, zend_long cells)
	{
		for (const StringItem &item : items) {
			if ((item.cells & cells) == cells) return true;
		}
		return false;
	}

	static zv::Val typeListError(const char *method)
	{
		zend_type_error("phpstan_turbo: ScalarUnion::%s() expects lists of %s", method, ptcls::type);
		return zv::Val();
	}

	/* }}} */
};

} // namespace phpstanturbo

using phpstanturbo::ScalarUnion;

zv::Val pt_scalar_union_intersect_integers(zval *operands)
{
	return ScalarUnion::intersectIntegers(operands);
}

zv::Val pt_scalar_union_remove_integers(zval *members, zval *membersToRemove)
{
	return ScalarUnion::removeIntegers(members, membersToRemove);
}

bool pt_scalar_union_union_numbers(const std::vector<pt_number_member> &members, std::vector<zv::Val> &ranges, std::vector<zval *> &constants)
{
	return ScalarUnion::unionNumbersOf(members, ranges, constants);
}

zv::Val pt_scalar_union_union_strings(zval *refinements, zval *constantStrings)
{
	return ScalarUnion::unionStrings(refinements, constantStrings);
}

/* {{{ engine ABI glue: parameter parsing + registration */

PT_MINIT_REGISTRATION(pt_register_scalar_union)
{
	reg::Class cls("PHPStan\\Type\\ScalarUnion");
	ptdecl::ScalarUnion::declareClass(cls);
	ptdecl::ScalarUnion::declareProperties(cls);

	cls.method<&ScalarUnion::unionNumbers, zp::Arr>(sigs::unionNumbers);
	cls.method<&ScalarUnion::intersectIntegers, zp::Arr>(sigs::intersectIntegers);
	cls.method<&ScalarUnion::removeIntegers, zp::Arr, zp::Arr>(sigs::removeIntegers);
	cls.method<&ScalarUnion::unionStrings, zp::Arr, zp::Arr>(sigs::unionStrings);

	cls.shadow(&pt_ce_scalar_union);
}

/* }}} */
