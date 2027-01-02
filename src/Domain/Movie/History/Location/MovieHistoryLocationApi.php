<?php declare(strict_types=1);

namespace Movary\Domain\Movie\History\Location;

use RuntimeException;

class MovieHistoryLocationApi
{
    public function __construct(private readonly MovieHistoryLocationRepository $locationRepository)
    {
    }

    public function createLocation(int $userId, string $name, bool $isCinema, bool $isPublic = false) : void
    {
        $this->locationRepository->createLocation($userId, $name, $isCinema, $isPublic);
    }

    public function createOrUpdate(int $userId, string $locationName) : int
    {
        $location = $this->findLocationByName($userId, $locationName);

        if ($location === null) {
            $this->createLocation($userId, $locationName, false);

            $location = $this->fetchLocationByName($userId, $locationName);
        }

        return $location->getId();
    }

    public function countLocationsByUserId(int $userId) : int
    {
        return $this->locationRepository->countLocationsByUserId($userId);
    }

    public function deleteLocation(int $locationId) : void
    {
        $this->locationRepository->deleteLocation($locationId);
    }

    public function fetchLocationByName(int $userId, string $locationName) : MovieHistoryLocationEntity
    {
        $location = $this->locationRepository->findLocationByName($userId, $locationName);

        if ($location === null) {
            throw new RuntimeException('Location not found: ' . $locationName);
        }

        return $location;
    }

    public function findLocationById(int $locationId) : ?MovieHistoryLocationEntity
    {
        return $this->locationRepository->findLocationById($locationId);
    }

    public function findLocationByName(int $userId, string $locationName) : ?MovieHistoryLocationEntity
    {
        return $this->locationRepository->findLocationByName($userId, $locationName);
    }

    public function findLocationsByUserId(int $userId) : MovieHistoryLocationEntityList
    {
        return $this->locationRepository->findLocationsByUserId($userId);
    }

    public function findLocationsByUserIdPaginated(
        int $userId,
        int $limit,
        int $offset,
    ) : MovieHistoryLocationEntityList {
        return $this->locationRepository->findLocationsByUserIdPaginated($userId, $limit, $offset);
    }

    public function updateLocation(int $locationId, string $name, bool $isCinema, ?bool $isPublic = null) : void
    {
        $this->locationRepository->updateLocation($locationId, $name, $isCinema, $isPublic);
    }
}
