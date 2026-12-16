<?php

namespace ConstantParameterCheckInstantiation;

// finfo::__construct - correct
new \finfo(FILEINFO_MIME);

// finfo::__construct - correct bitmask
new \finfo(FILEINFO_MIME_TYPE | FILEINFO_MIME_ENCODING);

// finfo::__construct - wrong constant
new \finfo(SORT_REGULAR);

// IntlDateFormatter::__construct - correct
new \IntlDateFormatter('en_US', \IntlDateFormatter::FULL, \IntlDateFormatter::SHORT);

// IntlDateFormatter::__construct - wrong constant for $dateType
new \IntlDateFormatter('en_US', \IntlDateFormatter::GREGORIAN, \IntlDateFormatter::SHORT);

// constructors previously missing from the map
new \ArrayObject([], \ArrayObject::STD_PROP_LIST | \ArrayObject::ARRAY_AS_PROPS);
new \ArrayIterator([], \ArrayObject::ARRAY_AS_PROPS);
new \RecursiveArrayIterator([], \RecursiveArrayIterator::CHILD_ARRAYS_ONLY);
new \CachingIterator(new \ArrayIterator([]), \CachingIterator::FULL_CACHE);
new \RegexIterator(new \ArrayIterator([]), '/foo/', \RegexIterator::MATCH, \RegexIterator::USE_KEY);
new \RegexIterator(new \ArrayIterator([]), '/foo/', \RegexIterator::USE_KEY);
new \MultipleIterator(\MultipleIterator::MIT_NEED_ANY | \MultipleIterator::MIT_KEYS_ASSOC);
new \MultipleIterator(\MultipleIterator::MIT_KEYS_NUMERIC | \MultipleIterator::MIT_KEYS_ASSOC);
new \RecursiveTreeIterator(new \RecursiveArrayIterator([]), \RecursiveTreeIterator::BYPASS_CURRENT, \CachingIterator::CATCH_GET_CHILD, \RecursiveTreeIterator::CHILD_FIRST);
new \RecursiveTreeIterator(new \RecursiveArrayIterator([]), \RecursiveTreeIterator::BYPASS_KEY, \CachingIterator::CATCH_GET_CHILD, \RecursiveTreeIterator::PREFIX_LEFT);
