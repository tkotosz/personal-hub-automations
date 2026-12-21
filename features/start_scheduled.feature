Feature: Rules start on a schedule
  In order to have things done at set times
  As the owner
  I want scheduled rules to start at their time, in my time zone

  Rules:
    - One time, calendar times in the owner’s zone or an anchored elapsed interval.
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

  Scenario: A weekday routine catches up only the latest missed morning
    Given it is "2026-12-15T05:28:00Z"
    And the owner has the rule "Weekdays":
      """
      version: 2
      trigger: { schedule: { cron: "0 8 * * 1-5" } }
      steps:
        - call: activities_list
      """
    And it is "2026-12-21T09:00:00Z"
    When 1 minutes pass
    Then "activities_list" was called 1 times

  Scenario: A distant one-off has no run until it fires late
    Given it is "2026-12-15T05:28:00Z"
    And the owner has the rule "Future":
      """
      trigger: { schedule: { at: "2031-12-15T09:00:00+01:00" } }
      steps:
        - call: activities_list
      """
    When 1 minutes pass
    Then the rule "Future" ran 0 times
    Given it is "2031-12-17T09:00:00Z"
    When 2 minutes pass
    Then "activities_list" was called 1 times

  Scenario: Disabling a pending start removes it
    Given it is "2026-12-15T05:28:00Z"
    And the owner has the rule "Later":
      """
      trigger: { schedule: { at: "2026-12-15T06:00:00Z" } }
      steps:
        - call: activities_list
      """
    And the rule "Later" is off
    When 1 hours pass
    Then the rule "Later" ran 0 times
