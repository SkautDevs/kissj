<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiListDTO
{
    /**
     * @param list<ProgrammeApiSectionDTO> $sections
     * @param list<ProgrammeApiPlaceDTO> $places
     * @param list<ProgrammeApiSubcampDTO> $subcamps
     * @param list<ProgrammeApiProgrammeDTO> $programmes
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Programme sections of the event, in their sort order.'))]
        public array $sections,
        #[OA\Property(schema: new OA\Schema(description: 'Places of the event, used or not, by name then identifier.'))]
        public array $places,
        #[OA\Property(schema: new OA\Schema(
            description: 'Subcamp options of the event in their option order, empty when the event has none.',
        ))]
        public array $subcamps,
        #[OA\Property(schema: new OA\Schema(
            description: 'Programmes of the event that are not deleted, autoenrolled ones included, by start.',
        ))]
        public array $programmes,
        #[OA\Property]
        public ProgrammeApiEnrolmentWindowDTO $enrolment,
    ) {
    }
}
