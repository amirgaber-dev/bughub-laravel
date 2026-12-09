<?php

namespace AmirGaberDev\BugHub\Support;

/** A project account as the agent sees it: who it is and the state that explains most «I didn't get it» reports. */
class Account
{
    /**
     * @param string $type  the project's own word: user, captain, store…
     * @param array  $state flags and facts (online, blocked, devices…), shown as `reporter_state`
     * @param mixed  $model the underlying model, for the project's own providers
     */
    public function __construct(
        public string $type,
        public int|string $id,
        public ?string $name = null,
        public ?string $phone = null,
        public array $state = [],
        public mixed $model = null,
    ) {
    }

    /** What goes into the hub: no raw phone, no model. */
    public function toArray(): array
    {
        return array_filter([
            'type'  => $this->type,
            'id'    => $this->id,
            'name'  => $this->name,
            'phone' => Phone::mask($this->phone),
        ] + $this->state, fn ($v) => $v !== null);
    }
}
