from abc import ABC, abstractmethod
from typing import Any

from intelliconops_worker.models import JobRequest


class CloudProvider(ABC):
    @abstractmethod
    def execute(self, job: JobRequest) -> dict[str, Any]:
        raise NotImplementedError
