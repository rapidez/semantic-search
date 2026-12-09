export function semanticSearchQueryModifier(relevanceQuery, { query, search_attributes, fuzziness, indexName }) {
    if (!isProductIndex(indexName)) {
        return relevanceQuery
    }

    return productTypeBoost(query, keywordQueryMatch(query, search_attributes, fuzziness))
}

export function isProductIndex(indexName) {
    const productIndex = window.config.index.product

    return indexName === productIndex || indexName?.startsWith(productIndex + '_')
}

export function productTypeBoost(query, relevanceQuery) {
    // Multiply boost for product type and manual attributes existence.
    const functions = [...productTypeBoostFunctions(query), ...attributeBoostFunctions()]
    if (!functions.length) {
        return relevanceQuery
    }

    return {
        function_score: {
            query: relevanceQuery,
            functions: functions,
            score_mode: 'multiply',
            boost_mode: 'multiply',
        },
    }
}

function productTypeBoostFunctions(query) {
    const productType = window.config.searchkit.product_type_boost
    if (!productType?.fields?.length) {
        return []
    }

    return [
        {
            filter: {
                bool: {
                    should: queryVariants(query).map((variant) => ({
                        multi_match: {
                            query: variant,
                            fields: productType.fields,
                            operator: 'and',
                        },
                    })),
                },
            },
            weight: productType.factor ?? 1,
        },
    ]
}

function attributeBoostFunctions() {
    return Object.entries(window.config['semantic-search']?.boost_attributes ?? {}).map(([attribute, factor]) => ({
        filter: {
            exists: {
                field: attribute,
            },
        },
        weight: factor,
    }))
}

export function keywordQueryMatch(query, search_attributes, fuzziness) {
    const noFuzzyAttributes = window.config.searchkit.no_fuzzy_attributes ?? []
    const getFieldsMap = (boostMultiplier, filter = () => true) => {
        return search_attributes
            .filter((attribute) => filter(typeof attribute === 'string' ? attribute : attribute.field))
            .map((attribute) => {
                return typeof attribute === 'string' ? attribute : `${attribute.field}^${(attribute.weight || 1) * boostMultiplier}`
            })
    }

    // How many words of the query have to match, e.g. "2<-25%": all words up to 2 words, 75% for longer queries.
    const minimumShouldMatch = window.config['semantic-search']?.minimum_should_match
        ? { minimum_should_match: window.config['semantic-search'].minimum_should_match }
        : {}

    return {
        bool: {
            should: [
                {
                    bool: {
                        should: [
                            {
                                multi_match: {
                                    query,
                                    fields: getFieldsMap(1, (field) => !noFuzzyAttributes.includes(field)),
                                    fuzziness: fuzziness,
                                    ...minimumShouldMatch,
                                },
                            },
                            ...(noFuzzyAttributes.length
                                ? [
                                      {
                                          multi_match: {
                                              query,
                                              fields: getFieldsMap(1, (field) => noFuzzyAttributes.includes(field)),
                                              ...minimumShouldMatch,
                                          },
                                      },
                                  ]
                                : []),
                            {
                                multi_match: {
                                    query,
                                    fields: getFieldsMap(0.5),
                                    type: 'bool_prefix',
                                    ...minimumShouldMatch,
                                },
                            },
                        ],
                    },
                },
                {
                    multi_match: {
                        query,
                        type: 'phrase',
                        fields: getFieldsMap(2),
                    },
                },
                ...joinedQueryMatch(query, getFieldsMap(2)),
                ...crossFieldsQueryMatch(query),
                ...compoundQueryMatch(query),
                ...categoryQueryMatch(query),
                ...semanticQueryMatch(query),
            ],
        },
    }
}

function queryVariants(query) {
    const words = query.trim().split(/\s+/)
    if (!window.config['semantic-search']?.join_query_words || words.length < 2) {
        return [query]
    }

    return [query, words.join('')]
}

// A typo like "bak fiets" should still find the compound word "bakfiets"
function joinedQueryMatch(query, fields) {
    const [, joined] = queryVariants(query)
    if (!joined) {
        return []
    }

    return [
        {
            multi_match: {
                query: joined,
                fields: fields,
            },
        },
    ]
}

// All words have to match, but they may be spread over the attributes, like "gazelle damesfiets"
function crossFieldsQueryMatch(query) {
    const crossFields = window.config.searchkit.cross_fields_attributes
    if (!crossFields?.fields?.length) {
        return []
    }

    return [
        {
            multi_match: {
                query,
                type: 'cross_fields',
                fields: crossFields.fields,
                operator: 'and',
                boost: crossFields.weight ?? 1,
            },
        },
    ]
}

function compoundQueryMatch(query) {
    const compound = window.config['semantic-search']?.compound_cross_fields
    if (!compound?.fields?.length || query.trim().split(/\s+/).length < 2) {
        return []
    }

    return [
        {
            multi_match: {
                query,
                type: 'cross_fields',
                fields: compound.fields,
                operator: 'and',
                boost: compound.boost ?? 1,
            },
        },
    ]
}

function categoryQueryMatch(query) {
    const category = window.config.searchkit.category_attribute
    if (!category?.fields?.length) {
        return []
    }

    return [
        {
            multi_match: {
                query,
                fields: category.fields,
                operator: 'and',
                boost: category.weight ?? 1,
            },
        },
    ]
}

function semanticQueryMatch(query) {
    const semantic = window.config['semantic-search']?.semantic

    // Skip for SKUs and other codes, vector noise would outrank the exact match
    if (!semantic?.model_id || !/\p{L}{3,}/u.test(query)) {
        return []
    }

    return [
        {
            function_score: {
                query: {
                    neural: {
                        semantic_search_embedding: {
                            query_text: (semantic.query_prefix ?? '') + query,
                            model_id: semantic.model_id,
                            // The nearest products, or everything above the min_score
                            ...(semantic.k ? { k: semantic.k } : { min_score: semantic.min_score }),
                        },
                    },
                },
                // The scores are close together, only the part above the min_score is relevant
                script_score: {
                    script: {
                        source: 'Math.max(0, _score - params.min_score) * params.scale',
                        params: {
                            min_score: semantic.min_score,
                            scale: semantic.scale,
                        },
                    },
                },
                boost_mode: 'replace',
                // The nearest products can still be noise, don't let those count as a match
                ...(semantic.k ? { min_score: 0.0001 } : {}),
            },
        },
    ]
}
