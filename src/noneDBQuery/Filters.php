<?php

// noneDBQuery: the filters of the query builder beyond where()/orWhere() (those are Internal\Query\Matcher's)
// Built into noneDB.php by tools/build.php: edit here, never noneDB.php
trait noneDBQuery_Filters
{
    // ==========================================
    // FILTER HELPERS
    // ==========================================

    /**
     * Check if a record matches all the other filters (whereNot, whereIn, whereNotIn, like, notLike,
     * between, notBetween, search)
     */
    private function matchesAdvancedFilters(array $record): bool
    {
        foreach ($this->whereNotFilters as $fields) {
            foreach ($fields as $conditions) {
                if (\noneDB\Internal\Query\Matcher::matchesGroup($record, $conditions)) {
                    return false;
                }
            }
        }

        foreach ($this->whereInFilters as $filter) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $filter['field'], $has);
            if (!$has) {
                return false;
            }
            if (!\noneDB\Internal\Query\Matcher::isMember($value, $filter['values'])) {
                return false;
            }
        }

        foreach ($this->whereNotInFilters as $filter) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $filter['field'], $has);
            if ($has && \noneDB\Internal\Query\Matcher::isMember($value, $filter['values'])) {
                return false;
            }
        }

        foreach ($this->likeFilters as $like) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $like['field']);
            if (!is_scalar($value) || is_bool($value)) {
                return false;
            }
            if (!\noneDB\Internal\Query\Values::likeMatch($like['like'], (string)$value)) {
                return false;
            }
        }

        foreach ($this->notLikeFilters as $notLike) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $notLike['field']);
            if (is_scalar($value) && !is_bool($value) && \noneDB\Internal\Query\Values::likeMatch($notLike['like'], (string)$value)) {
                return false;
            }
        }

        foreach ($this->betweenFilters as $between) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $between['field'], $has);
            if (!$has) {
                return false;
            }
            $lo = \noneDB\Internal\Query\Values::compareValues($value, $between['min']);
            $hi = \noneDB\Internal\Query\Values::compareValues($value, $between['max']);
            if ($lo === null || $hi === null || $lo < 0 || $hi > 0) {
                return false;
            }
        }

        foreach ($this->notBetweenFilters as $notBetween) {
            $value = \noneDB\Internal\Query\Values::fieldValue($record, $notBetween['field'], $has);
            if (!$has) {
                continue;
            }
            $lo = \noneDB\Internal\Query\Values::compareValues($value, $notBetween['min']);
            $hi = \noneDB\Internal\Query\Values::compareValues($value, $notBetween['max']);
            if ($lo !== null && $hi !== null && $lo >= 0 && $hi <= 0) {
                return false;
            }
        }

        foreach ($this->searchFilters as $search) {
            $term = (string)$search['term'];
            if ($term === '') {
                continue;
            }
            $searchFields = empty($search['fields']) ? array_keys($record) : $search['fields'];
            $found = false;
            foreach ($searchFields as $field) {
                if (empty($search['fields']) && ($field === 'key' || $field === '_distance')) {
                    continue;
                } // not content
                $value = \noneDB\Internal\Query\Values::fieldValue($record, $field);
                if (!is_scalar($value) || is_bool($value)) {
                    continue;
                }
                if (\noneDB\Internal\Query\Matcher::containsIgnoreCase((string)$value, $term)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return false;
            }
        }

        return true;
    }

    private function hasAdvancedFilters(): bool
    {
        return !empty($this->whereNotFilters) || !empty($this->whereInFilters) || !empty($this->whereNotInFilters)
            || !empty($this->likeFilters) || !empty($this->notLikeFilters) || !empty($this->betweenFilters)
            || !empty($this->notBetweenFilters) || !empty($this->searchFilters);
    }

}
