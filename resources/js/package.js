import { addRelevanceQueryModifier } from 'Vendor/rapidez/core/resources/js/stores/useRelevanceQueryModifiers'
import { semanticSearchQueryModifier } from './semanticSearchQuery'

addRelevanceQueryModifier(semanticSearchQueryModifier)
