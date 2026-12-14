Feature: Rules start on a schedule
  In order to have things done at set times
  As the owner
  I want scheduled rules to start at their time, in my time zone

  Rules:
    - Every day at a time, or every hour at a minute, in the owner's time zone (Europe/Budapest).
    - A rule starts once for each of its times.

  Background:
    Given the services offer "activities_list"

  Scenario: A daily rule starts at its time, once
    Given it is "2026-12-15T05:28:00Z"
    And the owner has the rule "Morning":
      """
      trigger: { schedule: { every: day, at: "06:30" } }
      steps:
        - call: activities_list
      """
    When 1 minutes pass
    Then "activities_list" was not called
    When 1 minutes pass
    Then "activities_list" was called 1 times
    And the run succeeded
    When 1 minutes pass
    Then the rule "Morning" ran 1 time

  Scenario: An hourly rule starts every hour at its minute
    Given it is "2026-12-15T05:14:00Z"
    And the owner has the rule "Quarter past":
      """
      trigger: { schedule: { every: hour, at: ":15" } }
      steps:
        - call: activities_list
      """
    When 120 minutes pass
    Then the rule "Quarter past" ran 2 times
