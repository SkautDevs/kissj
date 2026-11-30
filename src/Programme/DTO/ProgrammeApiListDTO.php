<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

readonly class ProgrammeApiListDTO
{
    /**
     * @param list<ProgrammeApiSectionDTO> $sections
     * @param list<ProgrammeApiPlaceDTO> $places
     * @param list<ProgrammeApiSubcampDTO> $subcamps
     * @param list<ProgrammeApiProgrammeDTO> $programmes
     */
    public function __construct(
        public array $sections,
        public array $places,
        public array $subcamps,
        public array $programmes,
        public ProgrammeApiEnrolmentWindowDTO $enrolment,
    ) {
    }
}
