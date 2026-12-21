<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommandTemplate extends Model
{
    protected $fillable = [
        'name', 'label', 'category', 'description', 'command',
        'parameters', 'is_approved', 'requires_confirmation', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'is_approved' => 'boolean',
            'requires_confirmation' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function scopeApproved($query)
    {
        return $query->where('is_approved', true);
    }

    public function scopeByCategory($query, string $category)
    {
        return $query->where('category', $category);
    }

    /**
     * Render the template with the given parameter values.
     */
    public function render(array $params = []): string
    {
        $command = $this->command;
        foreach ($params as $key => $value) {
            $command = str_replace("{{$key}}", escapeshellarg($value), $command);
        }
        // Remove any unreplaced placeholders (template params left empty)
        $command = preg_replace('/\{[a-z_]+\}/i', '""', $command);

        return $command;
    }

    /**
     * Get the parameter names used in the template command string.
     */
    public function parameterNames(): array
    {
        preg_match_all('/\{([a-z_]+)\}/i', $this->command, $matches);

        return $matches[1] ?? [];
    }

    /**
     * Get the parameter definitions from the stored parameters JSON.
     */
    public function parameterDefinitions(): array
    {
        return $this->parameters ?? [];
    }
}
