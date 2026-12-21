Feature: A rule's own hourly limit
  In order to have a rule keep up with a burst of events, such as incoming mail
  As the owner
  I want a rule to say how many times an hour it may run

  Rules:
    - A rule's optional `maxRunsPerHour` (a whole number from 1 to 1000) replaces the default
      limit of 20 runs within an hour (features/limits.feature).
    - Past its own limit a rule turns itself off, and the owner is told the rule's number.

  Background:
    Given the services publish "activities.activity.*"

  Scenario: A rule with a higher limit keeps running past 20
    Given the owner has the rule "Mail burst":
      """
      maxRunsPerHour: 30
      trigger: { event: activities.activity.imported }
      steps:
        - delay: 1d
      """
    When 21 activities are imported within an hour
    Then the rule "Mail burst" ran 21 times
    And the rule "Mail burst" is on, not paused

  Scenario: A rule with its own limit pauses past it
    Given the owner has the rule "Small burst":
      """
      maxRunsPerHour: 25
      trigger: { event: activities.activity.imported }
      steps:
        - delay: 1d
      """
    When 26 activities are imported within an hour
    Then the rule "Small burst" ran 25 times
    And the rule "Small burst" is paused
    And the owner is notified "Automation paused": "Small burst ran 25 times within an hour, so it was turned off. Turn it on again once it is fixed."
