Feature: Old runs are purged
  In order not to keep what nobody looks at
  As the owner
  I want runs removed 30 days after they end

  Rules:
    - A run is kept for 30 days after it ended, then removed by the daily purge. A run not ended
      is kept.

  Scenario: A run is removed 30 days after it ended
    Given the services publish "activities.activity.*"
    And the services offer "activities_get" with the inputs "id: ID!"
    And the owner has the rule "Read":
      """
      trigger: { event: activities.activity.imported }
      steps:
        - { call: activities_get, inputs: { id: "{{ trigger.data.id }}" } }
      """
    And the event "activities.activity.imported" arrived with:
      """
      id: a1
      """
    And 29 days passed
    When the old runs are purged
    Then the rule "Read" ran 1 time
    When 2 days pass
    And the old runs are purged
    Then the rule "Read" ran 0 times
